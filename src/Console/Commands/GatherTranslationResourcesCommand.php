<?php

declare(strict_types=1);

namespace Nvl\Translatable\Console\Commands;

use Illuminate\Console\Command;
use Nvl\Support\Enums\SystemActor;
use Nvl\Translatable\Contracts\TranslationResourceAuthorizer;
use Nvl\Translatable\Exceptions\TranslationResourceException;
use Nvl\Translatable\Services\SystemTranslationResourceAuthorizer;
use Nvl\Translatable\Services\TranslationResourceGatherer;
use Nvl\Translatable\Services\TranslationResourceRegistry;

/**
 * Lists registered translation resources or gathers their normalized records.
 */
final class GatherTranslationResourcesCommand extends Command
{
    protected $signature = 'nvl:translatable:gather
        {resource? : Registered resource key}
        {--search= : Search registered base columns}
        {--missing= : Only records missing this locale}
        {--page=1 : Page number}
        {--per-page=100 : Records per page, bounded by the resource definition}
        {--json : Emit machine-readable JSON}';

    protected $description = 'Gather registered translatable resources from one central catalog';

    protected $help = 'Runs as SystemActor::Background. Bind Nvl\\Translatable\\Contracts\\TranslationResourceAuthorizer (or register a per-resource authorization callback) to explicitly permit SystemActor::Background for Report (catalog summaries) and List (resource records). The default authorizer denies all access.';

    /**
     * Execute the gathering command.
     */
    public function handle(
        TranslationResourceRegistry $resources,
        TranslationResourceGatherer $gatherer,
        TranslationResourceAuthorizer $authorizer,
    ): int {
        $resource = $this->argument('resource');
        $actor = SystemActor::Background;

        try {
            if (! is_string($resource) || $resource === '') {
                return $this->renderSummaries($gatherer, $actor);
            }

            $definition = $resources->get($resource);

            $paginator = $gatherer->gather(
                $resource,
                $actor,
                [
                    'search' => $this->stringOption('search'),
                    'missing_locale' => $this->stringOption('missing'),
                    'page' => max(1, (int) $this->option('page')),
                    'per_page' => min($definition->maximumPageSize, 500, max(1, (int) $this->option('per-page'))),
                ],
            );
        } catch (TranslationResourceException $exception) {
            return $this->reportFailure($exception, $authorizer);
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode([
                'resource' => $definition->metadata([]),
                'data' => array_map(
                    static fn (array $record): array => $record,
                    $paginator->items(),
                ),
                'pagination' => [
                    'currentPage' => $paginator->currentPage(),
                    'lastPage' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Label', 'Translated locales', 'Missing locales'],
            collect($paginator->items())
                ->map(static fn (array $record): array => [
                    (string) $record['id'],
                    $record['label'],
                    implode(', ', $record['translatedLocales']),
                    implode(', ', $record['missingLocales']),
                ])
                ->all(),
        );
        $this->info("Page {$paginator->currentPage()} of {$paginator->lastPage()} ({$paginator->total()} records).");

        return self::SUCCESS;
    }

    /**
     * Render resource coverage summaries.
     */
    private function renderSummaries(
        TranslationResourceGatherer $gatherer,
        SystemActor $actor,
    ): int {
        $summaries = $gatherer->summaries($actor);

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode(
                array_map(
                    static fn (array $summary): array => $summary,
                    $summaries,
                ),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));

            return self::SUCCESS;
        }

        $this->table(
            ['Resource', 'Label', 'Model', 'Fields', 'Records'],
            array_map(
                static fn (array $summary): array => [
                    $summary['key'],
                    $summary['label'],
                    $summary['model'],
                    implode(', ', $summary['fields']),
                    $summary['total'],
                ],
                $summaries,
            ),
        );

        return self::SUCCESS;
    }

    /**
     * Render a clean failure message and actionable authorizer guidance when gathering is denied.
     */
    private function reportFailure(
        TranslationResourceException $exception,
        TranslationResourceAuthorizer $authorizer,
    ): int {
        $this->error($exception->getMessage());

        if (str_contains($exception->getMessage(), 'does not authorize')) {
            if ($authorizer instanceof SystemTranslationResourceAuthorizer) {
                $this->warn(
                    'The default TranslationResourceAuthorizer denies every operation. Bind '
                    .TranslationResourceAuthorizer::class
                    .' (or configure a per-resource authorization callback) to allow SystemActor::Background for Report and List abilities.',
                );
            } else {
                $this->warn(
                    'nvl:translatable:gather runs as SystemActor::Background. Authorize SystemActor::Background for Report and List abilities in your '
                    .TranslationResourceAuthorizer::class
                    .' implementation or per-resource authorization callback.',
                );
            }
        }

        return self::FAILURE;
    }

    /**
     * Return one non-empty string option.
     */
    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}

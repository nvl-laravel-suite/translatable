<?php

declare(strict_types=1);

namespace Nvl\Translatable\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Nvl\Translatable\Contracts\SelfTranslatableModel;
use Nvl\Translatable\Contracts\TranslatableModel;
use Nvl\Translatable\Contracts\TranslatableResourceModel;
use Nvl\Translatable\Exceptions\TranslatableException;
use Nvl\Translatable\Exceptions\TranslationResourceException;
use Nvl\Translatable\RelatedTranslationDefinition;
use Nvl\Translatable\Relations\TranslationResourceBuilder;
use Nvl\Translatable\TranslationDefinition;
use Nvl\Translatable\TranslationResourceDefinition;
use WeakMap;

/**
 * Locates and preloads logical translatable resources across both storage strategies.
 *
 * @internal
 */
final readonly class TranslationResourceLocator
{
    /** @var WeakMap<Model, array{definition: TranslationDefinition, identityKey: string}> */
    private WeakMap $resolvedIdentities;

    /** Resolve central queries and preloads through canonical storage invariants. */
    public function __construct(
        private TranslationIdentityGuard $identityGuard,
        private RelatedTranslationStore $relatedTranslations,
    ) {
        $this->resolvedIdentities = new WeakMap;
    }

    /**
     * Build a query returning one deterministic representative per logical resource.
     *
     * @return Builder<Model>
     */
    public function query(TranslationResourceDefinition $resource): Builder
    {
        $model = $resource->newModel();

        if ($model instanceof TranslatableModel) {
            return $this->applyQueryScope($resource, $model->newQuery());
        }

        if (! $model instanceof SelfTranslatableModel) {
            throw TranslationResourceException::invalid(
                "Translation resource [{$resource->key}] uses an unsupported model contract.",
            );
        }

        $definition = $model->translationDefinition();
        $table = $model->getTable();
        $alias = 'translation_representatives';
        $query = $this->applyQueryScope($resource, $model->newQuery());
        $visibleRows = (clone $query)
            ->select(array_map(
                static fn (string $column): string => "{$table}.{$column}",
                [$definition->groupKey, $definition->localeKey],
            ))
            ->reorder()
            ->toBase()
            ->cloneWithout(['limit', 'offset']);

        return $query->whereNotExists(
            static function (QueryBuilder $query) use (
                $alias,
                $definition,
                $table,
                $visibleRows,
            ): void {
                $query->selectRaw('1')->fromSub($visibleRows, $alias)
                    ->whereColumn(
                        "{$alias}.{$definition->groupKey}",
                        "{$table}.{$definition->groupKey}",
                    )
                    ->whereColumn(
                        "{$alias}.{$definition->localeKey}",
                        '<',
                        "{$table}.{$definition->localeKey}",
                    );
            },
        );

    }

    /**
     * Find one logical resource and preload all of its locale rows.
     */
    public function find(
        TranslationResourceDefinition $resource,
        int|string $id,
    ): Model&TranslatableResourceModel {
        $model = $resource->newModel();
        $record = $model instanceof SelfTranslatableModel
            ? $this->findSelfRecord($resource, $model, $id)
            : $this->query($resource)->findOrFail($id);

        if (! $record instanceof TranslatableResourceModel) {
            throw TranslationResourceException::invalid(
                "Translation resource [{$resource->key}] returned an unsupported model.",
            );
        }

        $records = new Collection([$record]);
        $this->loadTranslations($records);

        return $record;
    }

    /**
     * Lock one logical resource and preload every locale row inside the caller's transaction.
     */
    public function lock(
        TranslationResourceDefinition $resource,
        int|string $id,
    ): Model&TranslatableResourceModel {
        $model = $resource->newModel();

        if ($model instanceof TranslatableModel) {
            $record = $this->query($resource)
                ->lockForUpdate()
                ->findOrFail($id);

            if (! $record instanceof TranslatableResourceModel) {
                throw TranslationResourceException::invalid(
                    "Translation resource [{$resource->key}] returned an unsupported model.",
                );
            }

            $record->load('translations');

            return $record;
        }

        if (! $model instanceof SelfTranslatableModel) {
            throw TranslationResourceException::invalid(
                "Translation resource [{$resource->key}] uses an unsupported model contract.",
            );
        }

        $definition = $model->translationDefinition();
        $query = $this->applyQueryScope($resource, $model->newQuery())
            ->lockForUpdate();
        $query->getQuery()
            ->where($definition->groupKey, $id)
            ->orderBy($definition->localeKey);
        $rows = $query->get();
        $record = $rows->first();

        if (! $record instanceof Model || ! $record instanceof SelfTranslatableModel) {
            $missingQuery = $this->applyQueryScope($resource, $model->newQuery());
            $missingQuery->getQuery()->where($definition->groupKey, $id);
            $missingQuery->firstOrFail();

            throw TranslationResourceException::invalid(
                "Translation resource [{$resource->key}] could not lock its logical group.",
            );
        }

        $record->setRelation('translations', $rows);

        return $record;
    }

    /**
     * Preload translation rows for a collection without per-resource queries.
     *
     * @param  Collection<int, covariant Model>  $records
     */
    public function loadTranslations(Collection $records): void
    {
        foreach ($records as $model) {
            unset($this->resolvedIdentities[$model]);
        }
        $record = $records->first();

        if (! $record instanceof TranslatableResourceModel) {
            return;
        }

        if (! $record instanceof TranslatableModel && ! $record instanceof SelfTranslatableModel) {
            return;
        }

        $definition = $record->translationDefinition();
        $logicalColumn = $definition instanceof RelatedTranslationDefinition
            ? $definition->ownerKey
            : $definition->groupKey;
        $identities = $this->canonicalIdentities(
            $records,
            $record,
            $definition,
            $logicalColumn,
        );
        $rowLogicalColumn = $definition instanceof RelatedTranslationDefinition
            ? $definition->foreignKey($record->getTable())
            : $logicalColumn;
        if ($definition instanceof RelatedTranslationDefinition) {
            $translation = new $definition->translationModel;
            if ($translation->getConnectionName() === null) {
                $translation->setConnection($record->getConnectionName());
            }
            $query = $this->relatedTranslations->scopeQuery(
                $translation->newQuery()->useWritePdo(),
                $identities[0]['canonical'],
                $definition,
            );
        } else {
            $query = $record->newQuery()->useWritePdo();
        }
        $query->where(function (Builder $nested) use ($identities, $rowLogicalColumn): void {
            foreach ($identities as $identity) {
                $nested->orWhere(function (Builder $branch) use ($identity, $rowLogicalColumn): void {
                    $branch->where($rowLogicalColumn, $identity['logical']);
                });
            }
        })->orderBy($definition->localeKey);
        $rowsByIdentity = [];
        foreach ($query->get() as $row) {
            foreach ($identities as $identity) {
                if ($this->identityGuard->sameIdentity($row->getRawOriginal($rowLogicalColumn), $identity['logical'])) {
                    $rowsByIdentity[$identity['identityKey']] ??= new Collection;
                    $rowsByIdentity[$identity['identityKey']]->push($row);
                    break;
                }
            }
        }

        foreach ($identities as $identity) {
            $identity['model']->setRelation(
                'translations',
                $rowsByIdentity[$identity['identityKey']] ?? new Collection,
            );
            $this->resolvedIdentities[$identity['model']] = [
                'definition' => $definition,
                'identityKey' => $identity['identityKey'],
            ];
        }
    }

    /** Consume a preloaded canonical identity key for version computation. */
    public function consumeResolvedIdentityKey(Model $model, TranslationDefinition $definition): ?string
    {
        $resolved = $this->resolvedIdentities[$model] ?? null;
        unset($this->resolvedIdentities[$model]);

        return $resolved !== null
            && $resolved['definition'] == $definition
            ? $resolved['identityKey']
            : null;
    }

    /**
     * Build a visible row query without representative reduction.
     *
     * @return Builder<Model>
     */
    public function rows(TranslationResourceDefinition $resource): Builder
    {
        $model = $resource->newModel();

        return $this->applyQueryScope($resource, $model->newQuery());
    }

    /**
     * Find one representative row by its logical grouped-resource key.
     */
    private function findSelfRecord(
        TranslationResourceDefinition $resource,
        Model&SelfTranslatableModel $model,
        int|string $id,
    ): Model {
        $query = $this->query($resource);
        $query->getQuery()->where($model->translationDefinition()->groupKey, $id);

        return $query->firstOrFail();
    }

    /**
     * Apply the resource's visibility boundary to every central query.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private function applyQueryScope(
        TranslationResourceDefinition $resource,
        Builder $query,
    ): Builder {
        $canonical = $resource->newModel();
        $this->assertCanonicalStorage($resource, $query, $canonical);

        if ($resource->queryScope !== null) {
            $query = ($resource->queryScope)($query);
            $this->assertCanonicalStorage($resource, $query, $canonical);
        }
        $query = $query->applyScopes();
        $query->getQuery()->applyBeforeQueryCallbacks();
        $this->assertCanonicalStorage($resource, $query, $canonical);
        $query->withoutGlobalScopes();
        $guarded = TranslationResourceBuilder::guarded(
            $query,
            $resource->key,
            $canonical,
        );

        return $guarded->useWritePdo();
    }

    /** Determine whether two batch models use the same canonical storage. */
    private function compatible(Model $expected, Model $candidate): bool
    {
        return $candidate::class === $expected::class
            && $candidate->getTable() === $expected->getTable()
            && $candidate->getConnection() === $expected->getConnection();
    }

    /**
     * Reload and validate every supplied owner through one canonical batch query.
     *
     * @param  Collection<int, covariant Model>  $records
     * @return list<array{model: Model, canonical: Model, identityKey: string, logical: int|string}>
     */
    private function canonicalIdentities(
        Collection $records,
        Model&TranslatableResourceModel $record,
        TranslationDefinition $definition,
        string $logicalColumn,
    ): array {
        $keyName = $record->getKeyName();
        $suppliedByKey = [];
        $keys = [];
        foreach ($records as $model) {
            if (! $model instanceof TranslatableResourceModel
                || ! $this->compatible($record, $model)
                || $model->translationDefinition() != $definition) {
                throw TranslationResourceException::invalid(
                    'Translation preload batches require one compatible model, connection, and translation definition.',
                );
            }
            $key = $model->getRawOriginal($keyName);
            if (! $model->exists || (! is_int($key) && ! is_string($key))) {
                throw TranslationResourceException::invalid(
                    'Translation preload batches require persisted logical identities.',
                );
            }
            $encodedKey = $this->encodedIdentity($this->identityGuard->canonicalKey($key));
            if (isset($suppliedByKey[$encodedKey])) {
                throw new TranslatableException('Translation preload batches cannot contain duplicate owners.');
            }
            $suppliedByKey[$encodedKey] = $model;
            $keys[] = $key;
        }
        $canonicalQuery = $record->newQuery()->useWritePdo();
        if ($record instanceof SelfTranslatableModel) {
            $canonicalQuery->withoutGlobalScope(SoftDeletingScope::class);
        }
        $canonicalRows = $canonicalQuery
            ->whereKey($keys)
            ->get();
        $canonicalByKey = [];
        foreach ($canonicalRows as $canonical) {
            $key = $canonical->getRawOriginal($keyName);
            if (! is_int($key) && ! is_string($key)) {
                throw new TranslatableException('Canonical translation owners require persisted keys.');
            }
            $encodedKey = $this->encodedIdentity($this->identityGuard->canonicalKey($key));
            if (isset($canonicalByKey[$encodedKey])) {
                throw new TranslatableException('Canonical translation owner identities must be unique.');
            }
            $canonicalByKey[$encodedKey] = $canonical;
        }
        if (count($canonicalByKey) !== count($suppliedByKey)) {
            throw new TranslatableException('A canonical translation owner is unavailable.');
        }
        $identities = [];
        $logicalIdentities = [];
        $identityColumns = array_values(array_unique([$record->getKeyName(), $logicalColumn]));
        foreach ($suppliedByKey as $encodedKey => $model) {
            $canonical = $canonicalByKey[$encodedKey] ?? null;
            if (! $canonical instanceof Model) {
                throw new TranslatableException('A canonical translation owner is unavailable.');
            }
            foreach ($identityColumns as $column) {
                $value = $canonical->getRawOriginal($column);
                if (! $this->identityGuard->sameIdentity($value, $model->getRawOriginal($column))
                    || ! $this->identityGuard->sameIdentity($value, $model->getAttribute($column))) {
                    throw new TranslatableException('The supplied translation owner identity is stale or forged.');
                }
            }
            $logical = $canonical->getRawOriginal($logicalColumn);
            if (! is_int($logical) && ! is_string($logical)) {
                throw new TranslatableException('Canonical translation owners require logical identities.');
            }
            $logicalKey = $this->encodedIdentity($this->identityGuard->canonicalKey($logical));
            if (isset($logicalIdentities[$logicalKey])) {
                throw new TranslatableException('Canonical translation logical identities must be unique.');
            }
            $logicalIdentities[$logicalKey] = true;
            $identities[] = [
                'model' => $model,
                'canonical' => $canonical,
                'identityKey' => $this->identityGuard->identityKey($canonical, $definition),
                'logical' => $logical,
            ];
        }

        return $identities;
    }

    /** Encode scalar and composite identities without string coercion collisions. */
    private function encodedIdentity(mixed $identity): string
    {
        return json_encode($identity, JSON_THROW_ON_ERROR);
    }

    /**
     * Reject callback replacement or mutation away from declared canonical SQL storage.
     *
     * @param  Builder<Model>  $query
     */
    private function assertCanonicalStorage(
        TranslationResourceDefinition $resource,
        Builder $query,
        Model $canonical,
    ): void {
        $model = $query->getModel();
        $base = $query->getQuery();

        if ($model::class !== $canonical::class
            || $model->getTable() !== $canonical->getTable()
            || $model->getConnection() !== $canonical->getConnection()
            || $base->getConnection() !== $canonical->getConnection()
            || $base->from !== $canonical->getTable()
            || $base->unions !== null) {
            throw TranslationResourceException::invalid(
                "Translation resource [{$resource->key}] query scope must preserve its registered model, table, and connection.",
            );
        }
    }
}

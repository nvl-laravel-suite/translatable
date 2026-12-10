<?php

declare(strict_types=1);

if (! in_array(dirname(__DIR__).'/Pest.php', get_included_files(), true)) {
    uses('Nvl\\Translatable\\Tests\\TestCase');
}

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Nvl\Support\Contracts\TextMatcher;
use Nvl\Support\Enums\SystemActor;
use Nvl\Translatable\Enums\TranslationFallbackPolicy;
use Nvl\Translatable\Enums\TranslationMutationPolicy;
use Nvl\Translatable\Enums\TranslationSyncMode;
use Nvl\Translatable\Exceptions\InvalidLocaleException;
use Nvl\Translatable\Exceptions\InvalidTranslatableFieldException;
use Nvl\Translatable\Exceptions\TranslatableException;
use Nvl\Translatable\Exceptions\TranslationResourceException;
use Nvl\Translatable\RelatedTranslationDefinition;
use Nvl\Translatable\SelfTranslationDefinition;
use Nvl\Translatable\Services\ContentLocale;
use Nvl\Translatable\Services\RelatedTranslationStore;
use Nvl\Translatable\Services\TranslationResourceRegistry;
use Nvl\Translatable\Services\TranslationResourceVersioner;
use Nvl\Translatable\Services\TranslationWriter;
use Nvl\Translatable\Tests\Fixtures\CloningTextMatcher;
use Nvl\Translatable\Tests\Support\RelatedLegacyOwner;
use Nvl\Translatable\Tests\Support\RelatedLegacyRow;
use Nvl\Translatable\Tests\Support\TestSelfTranslatableModel;
use Nvl\Translatable\Tests\Support\TestTimestampedTranslation;
use Nvl\Translatable\Tests\Support\TestTranslatableModel;
use Nvl\Translatable\Tests\Support\TestTranslatableModelTranslation;

beforeEach(function (): void {
    config()->set('nvl-translatable.locales', ['en', 'bg', 'en-GB']);
    config()->set('nvl-translatable.fallback_locales', ['en']);

    app(ContentLocale::class)->reset();

    Schema::dropIfExists('test_translatable_models_i18n');
    Schema::dropIfExists('test_translatable_models');

    Schema::create('test_translatable_models', function (Blueprint $table): void {
        $table->id();
        $table->string('slug')->nullable();
        $table->timestamps();
    });

    Schema::create('test_translatable_models_i18n', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('test_translatable_model_id')
            ->constrained('test_translatable_models')
            ->cascadeOnDelete();
        $table->string('locale', 35);
        $table->string('name')->nullable();
        $table->string('description')->nullable();
        $table->unique(
            ['test_translatable_model_id', 'locale'],
            'translatable_unique',
        );
    });

    app(TranslationResourceRegistry::class)->register('tests.models', TestTranslatableModel::class, 'Test models');
});

it('joins one exact localized row per owner without replacing owner identity or selections', function (): void {
    $first = TestTranslatableModel::query()->create(['slug' => 'first']);
    $second = TestTranslatableModel::query()->create(['slug' => 'second']);
    $missing = TestTranslatableModel::query()->create(['slug' => 'no-locale']);
    Schema::table('test_translatable_models_i18n', static fn (Blueprint $table) => $table->dropUnique('translatable_unique'));
    DB::table('test_translatable_models_i18n')->insert([
        ['test_translatable_model_id' => $first->id, 'locale' => 'bg', 'name' => 'Second'],
        ['test_translatable_model_id' => $first->id, 'locale' => 'bg', 'name' => 'Duplicate'],
        ['test_translatable_model_id' => $second->id, 'locale' => 'bg', 'name' => 'First'],
        ['test_translatable_model_id' => $missing->id, 'locale' => 'en', 'name' => 'Wrong locale'],
    ]);
    $query = TestTranslatableModel::query()->withJoinedTranslation('bg')
        ->whereNotNull('nvl_translation.name')->orderBy('nvl_translation.name')->addSelect('nvl_translation.name as joined_name');
    $page = $query->paginate(perPage: 1, page: 1);

    expect($page->total())->toBe(2)
        ->and($page->items()[0]->getKey())->toBe($second->id)
        ->and($page->items()[0]->getAttribute('joined_name'))->toBe('First')
        ->and(TestTranslatableModel::query()->withJoinedTranslation('bg')->count())->toBe(3)
        ->and(fn () => TestTranslatableModel::query()->withJoinedTranslation('bg', 'unsafe.name'))->toThrow(TranslatableException::class)
        ->and(fn () => TestTranslatableModel::query()->withJoinedTranslation('bg')->withJoinedTranslation('en'))->toThrow(TranslatableException::class);
});

it('matches Unicode translated substrings with literal wildcards and exact locales', function (): void {
    foreach (['СНИМКА_%! ΌΣ', 'СНИМКАaaa! ΌΣ'] as $index => $name) {
        $owner = TestTranslatableModel::query()->create(['slug' => 'example-'.$index]);
        DB::table('test_translatable_models_i18n')->insert(['test_translatable_model_id' => $owner->id, 'locale' => 'bg', 'name' => $name]);
    }
    expect(TestTranslatableModel::query()->whereTranslated('name', 'contains', 'снимка_%! ός', 'bg')->pluck('slug')->all())->toBe(['example-0'])
        ->and(TestTranslatableModel::query()->whereTranslated('name', 'not contains', 'снимка_%! ός', 'bg')->pluck('slug')->all())->toBe(['example-1'])
        ->and(TestTranslatableModel::query()->whereTranslated('name', 'contains', 'снимка', 'en')->count())->toBe(0);
});

it('keeps translated substring filters when a host matcher returns a cloned builder', function (): void {
    app()->bind(TextMatcher::class, CloningTextMatcher::class);
    foreach (['alpha' => ['bg', 'Alpha Snapshot'], 'beta' => ['bg', 'snapshot beta'], 'gamma' => ['bg', 'Gamma'], 'english' => ['en', 'Snapshot English']] as $slug => [$locale, $name]) {
        $owner = TestTranslatableModel::query()->create(['slug' => $slug]);
        DB::table('test_translatable_models_i18n')->insert(['test_translatable_model_id' => $owner->id, 'locale' => $locale, 'name' => $name]);
    }

    expect(TestTranslatableModel::query()->whereTranslated('name', 'contains', 'SNAPSHOT', 'bg')->orderBy('slug')->pluck('slug')->all())->toBe(['alpha', 'beta'])
        ->and(TestTranslatableModel::query()->whereTranslated('name', 'not contains', 'SNAPSHOT', 'bg')->orderBy('slug')->pluck('slug')->all())->toBe(['gamma']);
});

it('restores or rejects a soft-deleted exact related row according to the model policy', function (bool $restore, bool $uniqueIndex): void {
    config()->set('nvl-translatable.test_restore_deleted', $restore);
    Schema::table('test_translatable_models_i18n', static function (Blueprint $table) use ($uniqueIndex): void {
        $table->softDeletes('archived_at');
        if (! $uniqueIndex) {
            $table->dropUnique('translatable_unique');
        }
    });
    $owner = RelatedLegacyOwner::query()->create(['slug' => 'legacy']);
    $store = app(RelatedTranslationStore::class);
    $definition = $owner->translationDefinition();
    $initial = DB::transaction(fn () => $store->upsert($owner, $definition, 'bg', ['name' => 'Old', 'description' => 'Retained']));
    DB::transaction(fn () => $store->delete($owner, $definition, 'bg'));
    $upsert = fn () => DB::transaction(fn () => $store->upsert($owner, $definition, 'bg', ['name' => 'Restored']));

    if ($restore) {
        $row = $upsert();
        expect($row->getKey())->toBe($initial->getKey())->and($row->getAttribute('description'))->toBe('Retained')
            ->and($owner->translated('name', 'bg'))->toBe('Restored');
    } else {
        expect($upsert)->toThrow(TranslatableException::class, 'soft-deleted')
            ->and($owner->getTranslation('bg', withFallback: false))->toBeNull()
            ->and(RelatedLegacyRow::onlyTrashed()->sole()->getKey())->toBe($initial->getKey());
    }
    expect(DB::table('test_translatable_models_i18n')->count())->toBe(1);
})->with(['restore' => true, 'reject' => false])->with(['with unique index' => true, 'without unique index' => false]);

it('invalidates opt-in related value caching after writer mutations and bypasses it inside a transaction', function (): void {
    Schema::table('test_translatable_models_i18n', static fn (Blueprint $table) => $table->softDeletes('archived_at'));
    app(TranslationResourceRegistry::class)->register('tests.cached-related', RelatedLegacyOwner::class, 'Cached models');
    $owner = RelatedLegacyOwner::query()->create(['slug' => 'cached']);
    $writer = app(TranslationWriter::class);
    $versioner = app(TranslationResourceVersioner::class);
    $set = fn (string $name) => $writer->sync($owner, ['en' => ['name' => $name]], SystemActor::Background, $versioner->version($owner));
    $set('First');
    $copy = $owner->fresh();
    DB::enableQueryLog();
    try {
        expect($copy->translated('name', 'bg'))->toBe('First');
        DB::flushQueryLog();
        expect($copy->translated('name', 'bg'))->toBe('First')->and(DB::getQueryLog())->toBe([]);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    try {
        DB::transaction(function () use ($copy, $set): void {
            $set('Uncommitted');
            expect($copy->translated('name', 'bg'))->toBe('Uncommitted');
            throw new RuntimeException('rollback translation');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('rollback translation');
    }
    expect($copy->translated('name', 'bg'))->toBe('First');
    $set('Second');
    expect($copy->translated('name', 'bg'))->toBe('Second');
});

test('it rejects a revision read before a same-second translation change', function (): void {
    $this->freezeTime();
    $model = TestTranslatableModel::create(['slug' => 'same-second']);
    $writer = app(TranslationWriter::class);
    $versioner = app(TranslationResourceVersioner::class);
    $writer->sync($model, ['en' => ['name' => 'First']], SystemActor::Background, $versioner->version($model));

    $stale = $versioner->version($model);
    $writer->sync($model, ['en' => ['name' => 'Second']], SystemActor::Background, $stale);

    expect($versioner->version($model))->not->toBe($stale)
        ->and(fn () => $writer->sync($model, ['en' => ['name' => 'Lost']], SystemActor::Background, $stale))
        ->toThrow(TranslationResourceException::class)
        ->and($model->fresh()->translated('name', 'en'))->toBe('Second');
});

test('it rejects NUL-containing translation strings before any driver can truncate them', function (mixed $value): void {
    $model = TestTranslatableModel::create(['slug' => 'nul']);
    $version = app(TranslationResourceVersioner::class)->version($model);

    expect(fn () => app(TranslationWriter::class)->sync($model, ['en' => ['name' => $value]], SystemActor::Background, $version))
        ->toThrow(TranslatableException::class, 'NUL')
        ->and(TestTranslatableModelTranslation::query()->count())->toBe(0);
})->with([
    'text' => ["Head\0Tail"],
    'nested' => [['label' => "Head\0Tail"]],
]);

test('it writes and explicitly resolves translated attributes', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'test-slug']);
    $writer = app(TranslationWriter::class);

    $writer->sync($model, ['en' => ['name' => 'English Name']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));
    $writer->sync($model, ['bg' => ['name' => 'Bulgarian Name']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));

    expect($model->translated('name', 'en'))->toBe('English Name')
        ->and($model->translated('name', 'bg'))->toBe('Bulgarian Name')
        ->and($model->getAttribute('name'))->toBeNull();
});

test('it admits loaded related rows when the driver returns integer keys as numeric strings', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'stringified']);
    app(TranslationWriter::class)->sync($model, ['en' => ['name' => 'English Name']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));
    $pdo = DB::connection()->getPdo();
    $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

    try {
        $loaded = TestTranslatableModel::query()->with('translations')->findOrFail($model->id);
        $row = $loaded->getRelation('translations')->sole();

        expect($row->getRawOriginal('test_translatable_model_id'))->toBe((string) $model->id)
            ->and($loaded->getKey())->toBe($model->id)
            ->and($loaded->translated('name', 'en'))->toBe('English Name')
            ->and(app(RelatedTranslationStore::class)->rowsForOwners([$loaded])[0]->sole()->is($row))->toBeTrue();

        $row->setRawAttributes([...$row->getAttributes(), 'test_translatable_model_id' => '0'.$model->id], true);

        expect(fn () => $loaded->translated('name', 'en'))->toThrow(TranslatableException::class);
    } finally {
        $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    }
});

test('it resolves missing rows and null fields through deterministic fallback', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'test-slug']);
    $writer = app(TranslationWriter::class);

    $writer->sync($model, ['en' => [
        'name' => 'English Name',
        'description' => 'English description',
    ]], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));
    $writer->sync($model, ['bg' => [
        'name' => 'Bulgarian Name',
        'description' => null,
    ]], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));

    $nullFieldResolution = $model->resolveTranslation('description', 'bg');
    $missingRowResolution = $model->resolveTranslation('name', 'en-GB');

    expect($nullFieldResolution->value)->toBe('English description')
        ->and($nullFieldResolution->resolvedLocale)->toBe('en')
        ->and($nullFieldResolution->usedFallback())->toBeTrue()
        ->and($missingRowResolution->value)->toBe('English Name')
        ->and($missingRowResolution->requestedTranslationExists)->toBeFalse();
});

test('it resolves the normalized base locale before configured fallbacks', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'base-locale']);
    $writer = app(TranslationWriter::class);

    $writer->sync($model, ['en' => ['name' => 'Base English']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));
    $writer->sync($model, ['bg' => ['name' => 'Configured fallback']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));

    config()->set('nvl-translatable.fallback_locales', ['bg']);

    $resolution = $model->resolveTranslation('name', 'en-GB');

    expect($resolution->value)->toBe('Base English')
        ->and($resolution->resolvedLocale)->toBe('en');
});

test('it uses a deterministic persisted locale when any-available fallback is explicit', function (): void {
    config()->set('nvl-translatable.default_locale', 'en');
    config()->set('nvl-translatable.fallback_locales', []);
    config()->set(
        'nvl-translatable.fallback.policy',
        TranslationFallbackPolicy::AnyAvailable->value,
    );

    $model = TestTranslatableModel::create(['slug' => 'first-available']);
    $writer = app(TranslationWriter::class);

    $writer->sync($model, ['bg' => ['name' => 'Bulgarian']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));

    $resolution = $model->resolveTranslation('name', 'en-GB');

    expect($resolution->value)->toBe('Bulgarian')
        ->and($resolution->resolvedLocale)->toBe('bg');
});

test('it never falls back when exact-only resolution is configured', function (): void {
    config()->set(
        'nvl-translatable.fallback.policy',
        TranslationFallbackPolicy::ExactOnly->value,
    );
    $model = TestTranslatableModel::create(['slug' => 'exact-only']);
    $writer = app(TranslationWriter::class);

    $writer->sync($model, ['en' => ['name' => 'English']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));

    expect($model->resolveTranslation('name', 'bg')->isMissing())->toBeTrue()
        ->and($model->getTranslation('bg', withFallback: false))->toBeNull();
});

test('it treats an empty string as an intentional translated value', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'test-slug']);
    $writer = app(TranslationWriter::class);

    $writer->sync($model, ['en' => ['description' => 'Fallback description']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));
    $writer->sync($model, ['bg' => ['description' => '']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));

    $resolution = $model->resolveTranslation('description', 'bg');

    expect($resolution->value)->toBe('')
        ->and($resolution->resolvedLocale)->toBe('bg')
        ->and($resolution->usedFallback())->toBeFalse();
});

test('it uses request-scoped content locale when no locale is passed', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'test-slug']);
    $writer = app(TranslationWriter::class);

    $writer->sync($model, [
        'en' => ['name' => 'English Name'],
        'bg' => ['name' => 'Bulgarian Name'],
    ], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));

    app(ContentLocale::class)->set('bg');

    expect($model->translated('name'))->toBe('Bulgarian Name');
});

test('it falls back when the request locale is unavailable for the model', function (): void {
    config()->set('nvl-translatable.locales', ['en', 'bg', 'en-GB', 'fr']);
    app(ContentLocale::class)->set('fr');
    $model = TestTranslatableModel::create(['slug' => 'test-slug']);
    app(TranslationWriter::class)->sync($model, ['en' => ['name' => 'English Name']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));

    expect($model->getCurrentLocale())->toBe('en')
        ->and($model->translated('name'))->toBe('English Name');
});

test('it patches and replaces locale sets explicitly', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'test-slug']);
    $writer = app(TranslationWriter::class);

    $writer->sync($model, [
        'en' => ['name' => 'English Name'],
        'bg' => ['name' => 'Bulgarian Name'],
    ], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));
    $writer->sync($model, [
        'en' => ['description' => 'English description'],
    ], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));

    expect($model->getAvailableLocales())->toEqualCanonicalizing(['en', 'bg'])
        ->and($model->translated('name', 'en'))->toBe('English Name');

    $writer->sync($model, [
        'bg' => ['name' => 'Само български'],
    ], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model), TranslationSyncMode::Replace);

    expect($model->getAvailableLocales())->toBe(['bg'])
        ->and($model->translated('name', 'bg'))->toBe('Само български');
});

test('it returns normalized available locales in deterministic order', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'locale-order']);
    $writer = app(TranslationWriter::class);

    $writer->sync($model, [
        'en-GB' => ['name' => 'British'],
        'en' => ['name' => 'English'],
        'bg' => ['name' => 'Bulgarian'],
    ], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));
    $model->translations()->create([
        'locale' => 'fr',
        'name' => 'Unsupported legacy row',
    ]);

    expect($model->getAvailableLocales())->toBe(['bg', 'en', 'en-GB']);
});

test('it scopes queries by a validated translated attribute', function (): void {
    $first = TestTranslatableModel::create(['slug' => 'slug-1']);
    $second = TestTranslatableModel::create(['slug' => 'slug-2']);
    $writer = app(TranslationWriter::class);

    $writer->sync($first, ['en' => ['name' => 'Apple']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($first));
    $writer->sync($second, ['bg' => ['name' => 'Ябълка']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($second));

    $results = TestTranslatableModel::whereTranslated('name', 'Apple', locale: 'en')->get();

    expect($results)->toHaveCount(1)
        ->and($results->first()?->getKey())->toBe($first->getKey());
});

test('it exposes unambiguous null and non-null translated field scopes', function (): void {
    $nullDescription = TestTranslatableModel::create(['slug' => 'null-description']);
    $withDescription = TestTranslatableModel::create(['slug' => 'with-description']);
    $writer = app(TranslationWriter::class);
    $writer->sync($nullDescription, ['en' => ['name' => 'Null', 'description' => null]], SystemActor::Background, app(TranslationResourceVersioner::class)->version($nullDescription));
    $writer->sync($withDescription, ['en' => ['name' => 'Present', 'description' => 'Value']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($withDescription));

    expect(
        TestTranslatableModel::whereTranslationNull('description', 'en')->pluck('slug')->all(),
    )->toBe(['null-description'])
        ->and(
            TestTranslatableModel::whereTranslationNotNull('description', 'en')->pluck('slug')->all(),
        )->toBe(['with-description']);
});

test('translated comparisons distinguish explicit null from an omitted comparison value', function (): void {
    $null = TestTranslatableModel::create(['slug' => 'null']);
    $equals = TestTranslatableModel::create(['slug' => 'equals']);
    $null->translations()->create(['locale' => 'en', 'name' => null]);
    $equals->translations()->create(['locale' => 'en', 'name' => '=']);

    expect(TestTranslatableModel::whereTranslated('name', '=', null, 'en')->pluck('slug')->all())->toBe(['null'])
        ->and(TestTranslatableModel::whereTranslated('name', '!=', null, 'en')->pluck('slug')->all())->toBe(['equals'])
        ->and(TestTranslatableModel::whereTranslated('name', null, locale: 'en')->pluck('slug')->all())->toBe(['null'])
        ->and(TestTranslatableModel::whereTranslated('name', '=', locale: 'en')->pluck('slug')->all())->toBe(['equals']);
});

test('related locale batches keep canonical owner reads independent of locale count', function (): void {
    $counts = [];
    foreach ([['en'], ['en', 'bg', 'en-GB']] as $index => $locales) {
        $owner = TestTranslatableModel::create(['slug' => 'batch-'.$index]);
        $version = app(TranslationResourceVersioner::class)->version($owner);
        $connection = $owner->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($owner->getTable());
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        try {
            app(TranslationWriter::class)->sync($owner, array_fill_keys($locales, ['name' => 'Batch']), SystemActor::Background, $version);
            $counts[] = count(array_filter($connection->getQueryLog(), static fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select')
                && str_contains($query['query'], $table)
                && ! str_contains($query['query'], 'test_translatable_models_i18n')));
        } finally {
            $connection->disableQueryLog();
        }
        expect($owner->translations()->count())->toBe(count($locales));
    }

    expect($counts[1])->toBe($counts[0]);
});

test('related locale batches require the actual owner transaction before writing', function (): void {
    $owner = TestTranslatableModel::create(['slug' => 'batch-transaction']);

    expect(fn () => app(RelatedTranslationStore::class)->upsertMany($owner, $owner->translationDefinition(), ['en' => ['name' => 'Rejected']]))
        ->toThrow(TranslatableException::class)
        ->and($owner->translations()->count())->toBe(0);
});

test('it rejects undeclared fields in reads and query scopes', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'slug-1']);

    expect(fn () => $model->translated('slug', 'en'))
        ->toThrow(InvalidTranslatableFieldException::class)
        ->and(fn () => TestTranslatableModel::whereTranslated('slug', 'value', locale: 'en')->get())
        ->toThrow(InvalidTranslatableFieldException::class);
});

test('it validates a complete write map before changing translation rows', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'slug-1']);
    $writer = app(TranslationWriter::class);

    expect(fn () => $writer->sync($model, [
        'en' => ['name' => 'Valid'],
        'bg' => ['slug' => 'Not translatable'],
    ], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model)))->toThrow(InvalidTranslatableFieldException::class)
        ->and($model->translations()->count())->toBe(0)
        ->and(fn () => $writer->sync(new TestTranslatableModel, ['en' => ['name' => 'Unsaved']], SystemActor::Background, 'missing-revision'))
        ->toThrow(TranslatableException::class, 'persisted owner');
});

test('it rejects malformed write-map shapes before changing translation rows', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'invalid-shape']);
    $writer = app(TranslationWriter::class);

    expect(fn () => $writer->sync($model, [
        0 => ['name' => 'Missing locale key'],
    ], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model)))->toThrow(TranslatableException::class, 'string locale keys')
        ->and(fn () => $writer->sync($model, [
            'en' => 'not-an-attribute-map',
        ], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model)))->toThrow(TranslatableException::class, 'field-keyed array')
        ->and($model->translations()->count())->toBe(0);
});

test('it eager loads translated rows in bounded queries without probing storage again for each loaded read', function (): void {
    $writer = app(TranslationWriter::class);
    $create = static function (int $index) use ($writer): void {
        $model = TestTranslatableModel::create(['slug' => "slug-{$index}"]);
        $writer->sync($model, ['en' => ['name' => "Name {$index}"]], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));
    };
    $measure = static function (): array {
        $catalog = DB::getDriverName() === 'sqlite' ? 'sqlite_master' : 'information_schema.tables';
        $translationTable = DB::connection()->getQueryGrammar()->wrapTable('test_translatable_models_i18n');
        DB::flushQueryLog();
        DB::enableQueryLog();

        $models = TestTranslatableModel::withResolvedTranslations('bg')->get();
        $names = $models->map(
            static fn (TestTranslatableModel $model): mixed => $model->translated('name', 'bg'),
        );
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return [
            'total' => count($queries),
            'translation_reads' => count(array_filter($queries, static fn (string $query): bool => str_starts_with($query, 'select') && str_contains($query, $translationTable)
                && ! str_contains($query, $catalog))),
            'admission_probes' => count(array_filter($queries, static fn (string $query): bool => str_contains($query, $catalog))),
            'names' => $names->all(),
        ];
    };

    $create(1);
    $single = $measure();

    foreach (range(2, 25) as $index) {
        $create($index);
    }

    $populated = $measure();

    expect($populated['names'])->toHaveCount(25)
        ->and($populated['names'][0])->toBe('Name 1')
        ->and($single['translation_reads'])->toBe(1)
        ->and($populated['translation_reads'])->toBe($single['translation_reads'])
        ->and($populated['admission_probes'])->toBe(0)
        ->and($populated['total'] - $single['total'])->toBeLessThanOrEqual(24 * 3);
});

test('it validates loaded translation batches with constant fresh storage probes', function (): void {
    $writer = app(TranslationWriter::class);
    foreach (range(1, 25) as $index) {
        $model = TestTranslatableModel::create(['slug' => 'batch-'.$index]);
        $writer->sync($model, ['en' => ['name' => 'Name '.$index]], SystemActor::Background, app(TranslationResourceVersioner::class)->version($model));
    }
    $models = TestTranslatableModel::with('translations')->orderBy('id')->get()->all();
    $store = app(RelatedTranslationStore::class);
    $measure = static function (array $owners) use ($store): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $store->rowsForOwners($owners);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return [$result, count($queries)];
    };
    [$single, $singleQueries] = $measure([$models[0]]);
    [$batch, $batchQueries] = $measure($models);
    expect($single[0]->sole()->name)->toBe('Name 1')
        ->and($batch)->toHaveCount(25)
        ->and($batch[24]->sole()->name)->toBe('Name 25')
        ->and($batchQueries)->toBe($singleQueries)->toBeLessThanOrEqual(2);

    $models[0]->setRelation('translations', $models[1]->getRelation('translations'));
    expect(fn () => $store->rowsForOwners($models))->toThrow(TranslatableException::class)
        ->and($store->rowsForOwners([]))->toBe([]);
});

test('it resolves progressively less-specific locale parents', function (): void {
    config()->set('nvl-translatable.locales', ['zh', 'zh-Hant', 'zh-Hant-TW']);
    config()->set('nvl-translatable.default_locale', 'zh');
    config()->set('nvl-translatable.fallback_locales', []);
    $definition = new RelatedTranslationDefinition(
        translationModel: TestTranslatableModelTranslation::class,
        fields: ['name'],
        locales: ['zh', 'zh-Hant', 'zh-Hant-TW'],
    );

    expect($definition->localeChain('zh-Hant-TW'))->toBe([
        'zh-Hant-TW',
        'zh-Hant',
        'zh',
    ]);
});

test('model locale overrides can only narrow the global locale catalog', function (): void {
    config()->set('nvl-translatable.locales', ['en', 'bg']);

    $definition = new RelatedTranslationDefinition(
        translationModel: TestTranslatableModelTranslation::class,
        fields: ['name'],
        locales: ['en', 'fr'],
    );

    expect(fn () => $definition->supportedLocales())
        ->toThrow(TranslatableException::class, 'Model locales must be a subset');
});

test('configured fallback locales must be supported by the model catalog', function (): void {
    config()->set('nvl-translatable.locales', ['en', 'bg']);

    $definition = new RelatedTranslationDefinition(
        translationModel: TestTranslatableModelTranslation::class,
        fields: ['name'],
        locales: ['en', 'bg'],
        fallbackLocales: ['fr'],
    );

    expect(fn () => $definition->configuredFallbackLocales())
        ->toThrow(TranslatableException::class, 'locale [fr] is not supported');
});

test('explicit model fallbackLocales are not overridden by global fallbacks or default locale', function (): void {
    config()->set('nvl-core.locales.supported', ['en', 'bg']);
    config()->set('nvl-core.locales.default', 'en');
    config()->set('nvl-core.locales.fallbacks', ['en']);
    config()->set('nvl-translatable.locales', ['en', 'bg']);

    $narrowed = new RelatedTranslationDefinition(
        translationModel: TestTranslatableModelTranslation::class,
        fields: ['name', 'description'],
        foreignKey: 'test_translatable_model_id',
        locales: ['bg', 'en'],
        fallbackLocales: ['bg'],
        fallbackOnNull: false,
        cacheResolvedValues: true,
    );

    $empty = new RelatedTranslationDefinition(
        translationModel: TestTranslatableModelTranslation::class,
        fields: ['name'],
        locales: ['bg', 'en'],
        fallbackLocales: [],
    );

    $inherited = new RelatedTranslationDefinition(
        translationModel: TestTranslatableModelTranslation::class,
        fields: ['name'],
        locales: ['bg', 'en'],
    );

    $selfNarrowed = new SelfTranslationDefinition(
        groupKey: 'entry_key',
        fields: ['name'],
        locales: ['bg', 'en'],
        fallbackLocales: ['bg'],
    );

    expect($narrowed->configuredFallbackLocales())->toBe(['bg'])
        ->and($narrowed->localeChain('bg'))->toBe(['bg'])
        ->and($empty->configuredFallbackLocales())->toBe([])
        ->and($empty->localeChain('bg'))->toBe(['bg'])
        ->and($inherited->configuredFallbackLocales())->toBe(['en'])
        ->and($inherited->localeChain('bg'))->toBe(['bg', 'en'])
        ->and($selfNarrowed->configuredFallbackLocales())->toBe(['bg'])
        ->and($selfNarrowed->localeChain('bg'))->toBe(['bg']);

    $model = new class extends TestTranslatableModel
    {
        protected $table = 'test_translatable_models';

        public function getMorphClass(): string
        {
            return TestTranslatableModel::class;
        }

        protected function defineTranslations(): RelatedTranslationDefinition
        {
            return new RelatedTranslationDefinition(
                translationModel: TestTranslatableModelTranslation::class,
                fields: ['name', 'description'],
                foreignKey: 'test_translatable_model_id',
                locales: ['bg', 'en'],
                fallbackLocales: ['bg'],
                fallbackOnNull: false,
                cacheResolvedValues: true,
            );
        }
    };
    $model->save();
    $model->translations()->create([
        'locale' => 'en',
        'name' => 'English Only',
        'description' => 'English Description',
    ]);
    $fresh = $model->newQuery()->with('translations')->findOrFail($model->getKey());

    expect($fresh->translated('name', 'en'))->toBe('English Only')
        ->and($fresh->translated('name', 'bg'))->toBeNull()
        ->and($fresh->resolveTranslation('name', 'bg')->resolvedLocale)->toBeNull();
});

test('typed declarations reject structural collisions and malformed configuration', function (): void {
    expect(fn () => new RelatedTranslationDefinition(
        translationModel: TestTranslatableModelTranslation::class,
        fields: ['locale'],
    ))->toThrow(TranslatableException::class, 'Structural column')
        ->and(fn () => new RelatedTranslationDefinition(
            translationModel: TestTranslatableModelTranslation::class,
            fields: ['owner_id'],
            foreignKey: 'owner_id',
        ))->toThrow(TranslatableException::class, 'Structural column')
        ->and(fn () => new SelfTranslationDefinition(
            groupKey: 'entry_key',
            fields: ['name'],
            sharedFields: ['locale'],
        ))->toThrow(TranslatableException::class, 'shared field')
        ->and(fn () => (new SelfTranslationDefinition(
            groupKey: 'entry_key',
            fields: ['id'],
        ))->assertModel(new TestSelfTranslatableModel))
        ->toThrow(TranslatableException::class, 'primary key')
        ->and(fn () => (new RelatedTranslationDefinition(
            translationModel: TestTimestampedTranslation::class,
            fields: ['updated_at'],
        ))->assertModel(new TestTranslatableModel))
        ->toThrow(TranslatableException::class, 'Structural column')
        ->and(fn () => (new SelfTranslationDefinition(
            groupKey: 'entry_key',
            fields: ['name'],
            sharedFields: ['created_at'],
        ))->assertModel(new TestTimestampedTranslation))
        ->toThrow(TranslatableException::class, 'model-managed column');

    config()->set('nvl-translatable.locales', ['en', 42]);
    $definition = new RelatedTranslationDefinition(
        translationModel: TestTranslatableModelTranslation::class,
        fields: ['name'],
    );

    expect(fn () => $definition->supportedLocales())
        ->toThrow(TranslatableException::class, 'locale must be a string');
});

test('native definitions retain explicit fallback and mutation policies', function (): void {
    $definition = new RelatedTranslationDefinition(
        translationModel: TestTranslatableModelTranslation::class,
        fields: ['name'],
        fallbackPolicy: TranslationFallbackPolicy::AnyAvailable,
        mutationPolicy: TranslationMutationPolicy::OwningServiceOnly,
    );
    $roundTripped = $definition;

    expect($roundTripped->fallbackPolicy)->toBe(TranslationFallbackPolicy::AnyAvailable)
        ->and($roundTripped->mutationPolicy)->toBe(TranslationMutationPolicy::OwningServiceOnly);
});

test('it resolves all fields from one admitted translation collection', function (): void {
    $owner = TestTranslatableModel::create(['slug' => 'one-collection']);
    app(TranslationWriter::class)->sync($owner, ['en' => ['name' => 'Name', 'description' => 'Description']], SystemActor::Background, app(TranslationResourceVersioner::class)->version($owner));
    $owner->unsetRelation('translations');
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        expect($owner->getTranslatedAttributes('en'))->toBe(['name' => 'Name', 'description' => 'Description']);
        expect(DB::getQueryLog())->toHaveCount(1);
    } finally {
        DB::disableQueryLog();
    }
});

test('exposes one typed translation definition API without compatibility adapters', function (): void {
    expect(class_exists('Nvl\\Translatable\\TranslatableOptions'))->toBeFalse()
        ->and(class_exists('Nvl\\Translatable\\SelfTranslatableOptions'))->toBeFalse()
        ->and(method_exists(TestTranslatableModel::class, 'translationOptions'))->toBeFalse();
});

test('related store writes normalize the locale and reject undeclared locales and fields', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'store-validation']);
    $store = app(RelatedTranslationStore::class);
    $definition = $model->translationDefinition();
    $upsert = static fn (string $locale, array $attributes): mixed => DB::transaction(
        static fn () => $store->upsert($model, $definition, $locale, $attributes),
    );

    expect($upsert('en_gb', ['name' => 'British'])->getAttribute('locale'))->toBe('en-GB')
        ->and(fn () => $upsert('fr', ['name' => 'French']))->toThrow(InvalidLocaleException::class)
        ->and(fn () => $upsert('not a locale', ['name' => 'Broken']))->toThrow(InvalidLocaleException::class)
        ->and(fn () => $upsert('en', ['name' => 'Name', 'id' => 999]))->toThrow(InvalidTranslatableFieldException::class)
        ->and(fn () => $upsert('en', ['test_translatable_model_id' => 999]))->toThrow(InvalidTranslatableFieldException::class)
        ->and(TestTranslatableModelTranslation::query()->pluck('locale')->all())->toBe(['en-GB']);
});

test('related store direct deletes normalize and validate locales so the intended rows are removed', function (): void {
    $model = TestTranslatableModel::create(['slug' => 'store-delete-normalization']);
    $store = app(RelatedTranslationStore::class);
    $definition = $model->translationDefinition();

    DB::transaction(static function () use ($store, $model, $definition): void {
        $store->upsert($model, $definition, 'en', ['name' => 'English']);
        $store->upsert($model, $definition, 'bg', ['name' => 'Bulgarian']);
        $store->upsert($model, $definition, 'en-GB', ['name' => 'British']);
    });

    expect(DB::transaction(static fn (): bool => $store->delete($model, $definition, 'BG')))->toBeTrue()
        ->and(TestTranslatableModelTranslation::query()->orderBy('locale')->pluck('locale')->all())
        ->toBe(['en', 'en-GB']);

    DB::transaction(static fn () => $store->deleteExcept($model, $definition, ['en_gb', 'EN-GB']));

    expect(TestTranslatableModelTranslation::query()->pluck('locale')->all())->toBe(['en-GB'])
        ->and(fn () => DB::transaction(static fn (): bool => $store->delete($model, $definition, 'fr')))
        ->toThrow(InvalidLocaleException::class)
        ->and(fn () => DB::transaction(static fn () => $store->deleteExcept($model, $definition, ['en-GB', 'not a locale'])))
        ->toThrow(InvalidLocaleException::class)
        ->and(TestTranslatableModelTranslation::query()->pluck('locale')->all())->toBe(['en-GB']);
});

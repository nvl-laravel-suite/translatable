<?php

declare(strict_types=1);

if (! in_array(dirname(__DIR__).'/Pest.php', get_included_files(), true)) {
    uses('Nvl\\Translatable\\Tests\\TestCase');
}

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Nvl\Support\Enums\SystemActor;
use Nvl\Translatable\Enums\RelatedTranslationDeletedRowPolicy;
use Nvl\Translatable\Enums\TranslationSyncMode;
use Nvl\Translatable\Events\TranslationResourceSynced;
use Nvl\Translatable\Exceptions\TranslatableException;
use Nvl\Translatable\RelatedTranslationDefinition;
use Nvl\Translatable\Services\RelatedTranslationStore;
use Nvl\Translatable\Services\TranslationDoctor;
use Nvl\Translatable\Services\TranslationResourceRegistry;
use Nvl\Translatable\Services\TranslationResourceVersioner;
use Nvl\Translatable\Services\TranslationWriter;
use Nvl\Translatable\Tests\Support\DefaultSoftDeletingRelatedOwner;
use Nvl\Translatable\Tests\Support\RelatedIdentitySchema;
use Nvl\Translatable\Tests\Support\SoftDeletingRelatedOwner;
use Nvl\Translatable\Tests\Support\SoftDeletingRelatedTranslation;

beforeEach(function (): void {
    RelatedIdentitySchema::create(Schema::getFacadeRoot(), uniqueIndex: false);
    $this->owner = SoftDeletingRelatedOwner::query()->create(['slug' => 'identity']);
});

afterEach(function (): void {
    RelatedIdentitySchema::drop(Schema::getFacadeRoot());
});

it('rejects several active rows for one owner and locale', function (bool $restore): void {
    config()->set('nvl-translatable.test_restore_deleted', $restore);
    $rows = DB::table('related_identity_translations');
    $rows->insert([
        ['related_identity_owner_id' => $this->owner->id, 'locale' => 'bg', 'name' => 'First'],
        ['related_identity_owner_id' => $this->owner->id, 'locale' => 'bg', 'name' => 'Second'],
    ]);
    $store = app(RelatedTranslationStore::class);

    expect(fn () => DB::transaction(fn () => $store->upsert($this->owner, $this->owner->translationDefinition(), 'bg', ['name' => 'Third'])))
        ->toThrow(TranslatableException::class, 'Several active translation rows')
        ->and(DB::table('related_identity_translations')->orderBy('id')->pluck('name')->all())->toBe(['First', 'Second']);
})->with(['restore' => true, 'reject' => false]);

it('rejects several soft-deleted rows for one owner and locale', function (bool $restore, string $message): void {
    config()->set('nvl-translatable.test_restore_deleted', $restore);
    DB::table('related_identity_translations')->insert([
        ['related_identity_owner_id' => $this->owner->id, 'locale' => 'bg', 'name' => 'First', 'deleted_at' => now()],
        ['related_identity_owner_id' => $this->owner->id, 'locale' => 'bg', 'name' => 'Second', 'deleted_at' => now()],
    ]);
    $store = app(RelatedTranslationStore::class);

    expect(fn () => DB::transaction(fn () => $store->upsert($this->owner, $this->owner->translationDefinition(), 'bg', ['name' => 'Third'])))
        ->toThrow(TranslatableException::class, $message)
        ->and(SoftDeletingRelatedTranslation::query()->count())->toBe(0)
        ->and(SoftDeletingRelatedTranslation::onlyTrashed()->count())->toBe(2);
})->with([
    'restore' => [true, 'Several soft-deleted translation rows'],
    'reject' => [false, 'A soft-deleted translation row blocks'],
]);

it('rolls back the whole locale batch when a restore is interrupted', function (): void {
    config()->set('nvl-translatable.test_restore_deleted', true);
    $deleted = SoftDeletingRelatedTranslation::query()->forceCreate([
        'related_identity_owner_id' => $this->owner->id, 'locale' => 'bg', 'name' => 'Old', 'deleted_at' => now(),
    ]);
    SoftDeletingRelatedTranslation::restoring(static fn (): bool => false);
    $store = app(RelatedTranslationStore::class);

    expect(fn () => DB::transaction(fn () => $store->upsertMany($this->owner, $this->owner->translationDefinition(), [
        'en' => ['name' => 'English'],
        'bg' => ['name' => 'Restored'],
    ])))->toThrow(TranslatableException::class, 'Restoring the soft-deleted translation row was interrupted')
        ->and(SoftDeletingRelatedTranslation::query()->count())->toBe(0)
        ->and(SoftDeletingRelatedTranslation::onlyTrashed()->sole()->only(['id', 'name']))->toBe(['id' => $deleted->id, 'name' => 'Old']);
});

it('keeps a soft-deleted row as history and adds a fresh active row under KeepHistory', function (): void {
    config()->set('nvl-translatable.test_deleted_row_policy', 'keep_history');
    $deleted = SoftDeletingRelatedTranslation::query()->forceCreate([
        'related_identity_owner_id' => $this->owner->id, 'locale' => 'bg', 'name' => 'Old', 'deleted_at' => now(),
    ]);
    $store = app(RelatedTranslationStore::class);

    DB::transaction(fn () => $store->upsert($this->owner, $this->owner->translationDefinition(), 'bg', ['name' => 'New']));
    DB::transaction(fn () => $store->upsert($this->owner, $this->owner->translationDefinition(), 'bg', ['name' => 'Newer']));

    expect(SoftDeletingRelatedTranslation::query()->pluck('name')->all())->toBe(['Newer'])
        ->and(SoftDeletingRelatedTranslation::query()->sole()->getKey())->not->toBe($deleted->getKey())
        ->and(SoftDeletingRelatedTranslation::onlyTrashed()->sole()->getKey())->toBe($deleted->getKey());
});

it('recreates a deleted KeepHistory locale only once the complete unique index is gone', function (bool $completeIndex): void {
    config()->set('nvl-translatable.test_deleted_row_policy', 'keep_history');
    DB::statement('CREATE UNIQUE INDEX history_active ON related_identity_translations (related_identity_owner_id, locale) WHERE deleted_at IS NULL');
    if ($completeIndex) {
        DB::statement('CREATE UNIQUE INDEX history_complete ON related_identity_translations (related_identity_owner_id, locale)');
    }
    app(TranslationResourceRegistry::class)->register('tests.history', SoftDeletingRelatedOwner::class, 'History models');
    $store = app(RelatedTranslationStore::class);
    $definition = $this->owner->translationDefinition();
    $original = DB::transaction(fn () => $store->upsert($this->owner, $definition, 'bg', ['name' => 'Original']));
    DB::transaction(fn () => $store->delete($this->owner, $definition, 'bg'));
    $doctorErrors = implode("\n", app(TranslationDoctor::class)->inspect()->errors);
    $recreate = fn () => DB::transaction(fn () => $store->upsert($this->owner, $definition, 'bg', ['name' => 'Recreated']));

    if ($completeIndex) {
        expect($doctorErrors)->toContain('keeps the complete unique index [history_complete]')
            ->and($recreate)->toThrow(TranslatableException::class, 'A soft-deleted translation row blocks')
            ->and(SoftDeletingRelatedTranslation::query()->count())->toBe(0);
    } else {
        expect($doctorErrors)->not->toContain('Resource [tests.history]')
            ->and($recreate()->getKey())->not->toBe($original->getKey())
            ->and(SoftDeletingRelatedTranslation::query()->sole()->getAttribute('name'))->toBe('Recreated');
    }
    expect(SoftDeletingRelatedTranslation::onlyTrashed()->sole()->getKey())->toBe($original->getKey());
})->with(['active-only index' => false, 'active-only and complete index' => true]);

it('rolls back the entire batch when a later model save is vetoed', function (bool $existing): void {
    Event::fake([TranslationResourceSynced::class]);
    app(TranslationResourceRegistry::class)->register('tests.history', SoftDeletingRelatedOwner::class, 'History models');
    if ($existing) {
        SoftDeletingRelatedTranslation::query()->forceCreate(['related_identity_owner_id' => $this->owner->id, 'locale' => 'bg', 'name' => 'Old']);
    }
    SoftDeletingRelatedTranslation::saving(static fn (SoftDeletingRelatedTranslation $row): ?bool => $row->getAttribute('locale') === 'bg' ? false : null);

    expect(fn () => app(TranslationWriter::class)->sync(
        $this->owner,
        ['en' => ['name' => 'English'], 'bg' => ['name' => 'Vetoed']],
        SystemActor::Background,
        app(TranslationResourceVersioner::class)->version($this->owner),
    ))->toThrow(TranslatableException::class, 'A model observer interrupted saving the translation row.')
        ->and(SoftDeletingRelatedTranslation::query()->orderBy('locale')->pluck('name', 'locale')->all())->toBe($existing ? ['bg' => 'Old'] : []);
    Event::assertNotDispatched(TranslationResourceSynced::class);
})->with(['created row' => false, 'updated row' => true]);

it('reports a complete unique index left enforcing but invalid by a failed concurrent build', function (): void {
    $connection = DB::connection();
    if ($connection->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Only PostgreSQL keeps a ready but invalid index after a cancelled concurrent build.');
    }
    config()->set('nvl-translatable.test_deleted_row_policy', 'keep_history');
    DB::statement('CREATE UNIQUE INDEX history_active ON related_identity_translations (related_identity_owner_id, locale) WHERE deleted_at IS NULL');
    app(TranslationResourceRegistry::class)->register('tests.history', SoftDeletingRelatedOwner::class, 'History models');
    $store = app(RelatedTranslationStore::class);
    $definition = $this->owner->translationDefinition();
    DB::transaction(fn () => $store->upsert($this->owner, $definition, 'bg', ['name' => 'Original']));
    DB::transaction(fn () => $store->delete($this->owner, $definition, 'bg'));

    $source = $connection->getConfig();
    unset($source['name']);
    config()->set('database.connections.history_snapshot', $source);
    $snapshot = DB::connection('history_snapshot');
    $snapshot->statement('begin isolation level repeatable read');
    $snapshot->select('select 1');
    try {
        $connection->statement("set statement_timeout = '1500ms'");
        expect(fn () => $connection->statement('CREATE UNIQUE INDEX CONCURRENTLY history_complete ON related_identity_translations (related_identity_owner_id, locale)'))
            ->toThrow(QueryException::class, 'statement timeout');
    } finally {
        $connection->statement('set statement_timeout = 0');
        $snapshot->statement('rollback');
        $snapshot->disconnect();
    }
    expect((array) $connection->selectOne("select indisready, indisvalid from pg_index where indexrelid = 'history_complete'::regclass"))
        ->toBe(['indisready' => true, 'indisvalid' => false])
        ->and(implode("\n", app(TranslationDoctor::class)->inspect()->errors))->toContain('keeps the complete unique index [history_complete]')
        ->and(fn () => DB::transaction(fn () => $store->upsert($this->owner, $definition, 'bg', ['name' => 'Recreated'])))
        ->toThrow(TranslatableException::class, 'A soft-deleted translation row blocks');
});

it('defaults related translation definitions to Restore so soft-deleted locales can be reused', function (): void {
    $definition = new RelatedTranslationDefinition(
        translationModel: SoftDeletingRelatedTranslation::class,
        foreignKey: 'related_identity_owner_id',
        fields: ['name', 'description'],
    );

    expect($definition->deletedRowPolicy)->toBe(RelatedTranslationDeletedRowPolicy::Restore);

    RelatedIdentitySchema::drop(Schema::getFacadeRoot());
    RelatedIdentitySchema::create(Schema::getFacadeRoot(), uniqueIndex: true);

    $owner = DefaultSoftDeletingRelatedOwner::query()->create(['slug' => 'default-restore']);
    app(TranslationResourceRegistry::class)->register(
        'tests.default-soft-related',
        DefaultSoftDeletingRelatedOwner::class,
        'Default soft-deleting related models',
    );
    $writer = app(TranslationWriter::class);
    $versioner = app(TranslationResourceVersioner::class);

    $writer->sync($owner, [
        'en' => ['name' => 'English'],
        'bg' => ['name' => 'Old Bulgarian', 'description' => 'Retained'],
    ], SystemActor::Background, $versioner->version($owner));
    $initialBulgarian = SoftDeletingRelatedTranslation::query()->where('locale', 'bg')->sole();

    expect($writer->deleteLocale($owner, 'bg', SystemActor::Background, $versioner->version($owner)))->toBeTrue()
        ->and($owner->getAvailableLocales())->toBe(['en'])
        ->and(SoftDeletingRelatedTranslation::onlyTrashed()->where('locale', 'bg')->sole()->getKey())
        ->toBe($initialBulgarian->getKey());

    $restoredOwner = $writer->sync(
        $owner,
        ['bg' => ['name' => 'Restored Bulgarian']],
        SystemActor::Background,
        $versioner->version($owner),
    );
    $restored = SoftDeletingRelatedTranslation::query()->where('locale', 'bg')->sole();

    expect($restored->getKey())->toBe($initialBulgarian->getKey())
        ->and($restored->getAttribute('name'))->toBe('Restored Bulgarian')
        ->and($restored->getAttribute('description'))->toBe('Retained')
        ->and($restoredOwner->getAvailableLocales())->toBe(['bg', 'en'])
        ->and(SoftDeletingRelatedTranslation::withTrashed()->count())->toBe(2);

    $writer->sync(
        $owner,
        ['en' => ['name' => 'English only']],
        SystemActor::Background,
        $versioner->version($owner),
        TranslationSyncMode::Replace,
    );

    expect(SoftDeletingRelatedTranslation::onlyTrashed()->where('locale', 'bg')->count())->toBe(1);

    $writer->sync(
        $owner,
        ['bg' => ['name' => 'Re-added after replace']],
        SystemActor::Background,
        $versioner->version($owner),
    );

    expect($owner->translated('name', 'bg'))->toBe('Re-added after replace')
        ->and(SoftDeletingRelatedTranslation::query()->where('locale', 'bg')->sole()->getKey())
        ->toBe($initialBulgarian->getKey())
        ->and(SoftDeletingRelatedTranslation::withTrashed()->count())->toBe(2);
});

it('matches mixed-case unique and active-only index names and defaults complete-index checks to true on other drivers', function (): void {
    config()->set('nvl-translatable.test_deleted_row_policy', 'restore');
    DB::statement('CREATE UNIQUE INDEX "History_Complete_Mixed" ON related_identity_translations (related_identity_owner_id, locale)');
    app(TranslationResourceRegistry::class)->register('tests.mixed', SoftDeletingRelatedOwner::class, 'Mixed-case index models');

    expect(implode("\n", app(TranslationDoctor::class)->inspect()->errors))
        ->not->toContain('Resource [tests.mixed]');

    DB::statement('DROP INDEX "History_Complete_Mixed"');
    config()->set('nvl-translatable.test_deleted_row_policy', 'keep_history');
    DB::statement('CREATE UNIQUE INDEX "History_Active_Mixed" ON related_identity_translations (related_identity_owner_id, locale) WHERE deleted_at IS NULL');

    expect(implode("\n", app(TranslationDoctor::class)->inspect()->errors))
        ->not->toContain('Resource [tests.mixed]');

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('getDriverName')->andReturn('mysql');
    $schema = Mockery::mock(Builder::class);
    $schema->shouldReceive('parseSchemaAndTable')->with('related_identity_translations')->andReturn([null, 'related_identity_translations']);
    $schema->shouldReceive('getConnection')->andReturn($connection);

    $doctor = app(TranslationDoctor::class);
    $method = new ReflectionMethod($doctor, 'isCompleteIndex');

    expect($method->invoke($doctor, $schema, 'related_identity_translations', 'History_Complete_Mixed'))->toBeTrue();
});

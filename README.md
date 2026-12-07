# NVL Translatable

Typed locale storage for Laravel 13 Eloquent models. The package supports a related translation table and grouped rows in the model's own table. It requires PHP 8.4 and nvl/core 7.x. nvl/ownership 7.x is optional for applications that declare protected resources.

Registered resource reads use the writer connection for visibility, canonical owner admission and translation preloads. A lagging read replica cannot expose a resource whose visibility has been revoked on the writer.
Eloquent actors are reloaded from their class-defined canonical storage before resource-level and host translation policies inspect them. Dirty keys, altered storage, detached actors and unavailable rows reject; caller attributes and loaded relations do not carry policy privileges. Non-Eloquent Authenticatable providers retain their own freshness and identity contracts, while the host policy still decides access. Explicit system actors remain subject to that policy.


## Declare storage

A related-table owner implements TranslatableModel and uses Translatable:

    final class Article extends Model implements TranslatableModel
    {
        use \Nvl\Translatable\Translatable;

        protected function defineTranslations(): \Nvl\Translatable\RelatedTranslationDefinition
        {
            return new \Nvl\Translatable\RelatedTranslationDefinition(
                translationModel: ArticleTranslation::class,
                foreignKey: 'article_id',
                fields: ['title', 'body'],
                locales: ['en', 'bg'],
                fallbackLocales: ['en'],
            );
        }
    }

A grouped-row model implements SelfTranslatableModel and uses SelfTranslatable:

    final class Entry extends Model implements SelfTranslatableModel
    {
        use \Nvl\Translatable\SelfTranslatable;

        protected function defineTranslations(): \Nvl\Translatable\SelfTranslationDefinition
        {
            return new \Nvl\Translatable\SelfTranslationDefinition(
                groupKey: 'entry_key',
                fields: ['name', 'description'],
                sharedFields: ['type'],
                locales: ['en', 'bg'],
                fallbackLocales: ['en'],
            );
        }
    }

Give related rows a foreign key and unique (foreign key, locale) index. Give grouped rows a stable group key, locale column, and unique logical group/locale index. When Ownership protects a resource, use its declared scope columns and adoption requirements too. getAllTranslations(), getAvailableLocales(), translated(), resolveTranslation(), and the model's locale/query scopes are available for reads. Attribute casts can stage fields for a host's authorized persistence workflow; they do not grant translation-management authority.

For a collection projection, use `RelatedTranslationStore::rowsForOwners($owners)` with a list of at most 1,000 related-table owner models. It loads missing relations in concrete storage groups and returns native translation collections in input order. Canonical owner identity, every loaded child, actual connection and current Ownership admission are validated together. Already loaded unowned batches use two fresh metadata probes per storage group for either one or 25 owners. Individual loaded model reads use one fresh probe instead of three; they deliberately recheck admission on every access. No authorization or schema result is cached across operations, so later adoption and scope changes still deny retained models.

Use `Article::query()->withJoinedTranslation('bg')` to filter or sort by an exact related locale. The left join exposes `nvl_translation.<field>` and retains the owner selection and identity. Explicitly add projections with aliases when the result needs translated SQL columns. Supply a distinct second argument to join another locale. Owners without that locale remain visible. If a legacy table contains duplicates, the join selects the lowest translation primary key and Doctor can report incompatible storage.

`whereTranslated('title', 'contains', $search, 'bg')` uses Core's text matcher for a literal substring. Use `not contains` for its complement among non-null values in the selected locale. Resource search also uses the shared matcher.

A host can bind its existing related table through `RelatedTranslationDefinition` using its translation model, owner key, foreign key and locale key. Run Doctor against the populated source and check locale uniqueness and ownership before switching application reads. For a soft-deleting locale table, the default `RelatedTranslationDeletedRowPolicy::Restore` policy restores and reuses a single matching soft-deleted row under the owner lock so deleting a locale does not permanently block recreating it later. Set `deletedRowPolicy: RelatedTranslationDeletedRowPolicy::Reject` when a soft-deleted row must continue refusing writes to that owner and locale. Both policies are checked under the owner lock inside the required source-connection transaction, so they hold even on a table without a unique index. Several active rows for one owner and locale are always rejected; under these two policies, several deleted rows are rejected too. A table that deliberately keeps deleted locale rows as history, with a unique index limited to active rows (`WHERE deleted_at IS NULL`), sets `deletedRowPolicy: RelatedTranslationDeletedRowPolicy::KeepHistory` to add a fresh active row next to them. Doctor requires that active-only index for KeepHistory and fails while a complete owner+locale index remains, because it would block the new rows.

Still add a complete owner and locale unique index in a host migration. Use the definition's partition and foreign-key columns, and leave out `owner_scope_key` for unowned storage:

    $table->unique(['owner_scope_key', 'article_id', 'locale'], 'article_translation_identity_unique');

Do not add `deleted_at` to the index: a soft-deleted row must keep reserving its owner and locale. Clean up existing duplicates before adding it.

Set `cacheResolvedValues: true` on a related definition to reuse resolved scalar values within the current request or job. Related mutations invalidate the owner's entries. Owned storage, transactions, and explicitly loaded relations read through their usual source.

## Register resources and host policy

Register each concrete model under a resource key. The provider can read nvl-translatable.resources, or the host can register at boot:

    $resources->register(
        key: 'articles',
        modelClass: Article::class,
        label: 'Articles',
        searchableColumns: ['slug'],
        displayColumns: ['slug'],
    );

Bind Nvl\Translatable\Contracts\TranslationResourceAuthorizer for Report, List, View, Synchronize, and Delete decisions. Its allows() method receives the actual Illuminate\Contracts\Auth\Authenticatable|Nvl\Support\Enums\SystemActor, ability, resource, and optional record. The default authorizer denies access. Persist ordinary actors before mutation; authorize background system actors explicitly in the host. Do not derive system authority from client input.

When native Ownership is installed, register the exact owner and translation resources with OwnershipResourceRegistry, adopt their storage, and enter work through Ownership's runner or verified public site. Translatable checks that active scope, source connection, parent relation, store generation, and resource query scope on reads and writes. Without Ownership installed, unowned resources work through Core's inert ownership contracts. A missing required owner scope denies access.

## Read a revision and mutate

TranslationResourceVersioner::version($article) is the supported current revision read. A consumer should use the canonical model returned by its own admitted query, then obtain a fresh revision for a write. The gatherer's normalized records also include version.

    $version = $versioner->version($article);

    $updated = $writer->sync(
        owner: $article,
        translations: ['bg' => ['title' => 'Заглавие']],
        actor: $user,
        expectedVersion: $version,
        mode: \Nvl\Translatable\Enums\TranslationSyncMode::Patch,
        resourceKey: 'articles',
    );

    $deleted = $writer->deleteLocale(
        owner: $updated,
        locale: 'bg',
        actor: $user,
        expectedVersion: $versioner->version($updated),
        resourceKey: 'articles',
    );

TranslationWriter starts its own transaction on the model's actual connection, locks and revalidates the canonical resource, checks host authorization, and compares the mandatory expected revision before writing. Patch preserves omitted locales; Replace deletes them. Explicit null is a value and differs from an omitted field. Unsupported locales, undeclared fields, oversized payloads, strings containing a NUL byte, stale versions, and out-of-scope resources fail before mutation. Events dispatch after commit.

For a grouped self-row definition with `allowDeletingLastTranslation: true`, deleting its final locale or replacing it with an empty map removes the visible logical group. Empty Replace returns the group identity and an empty `translations` relation; its model is non-persisted after hard deletion or accurately marked as trashed after soft deletion. The committed event contains the resulting empty-group revision. The group has no live representative for another writer call until the owning domain workflow creates or restores a row. The default definition protects its final locale.

The optional resource key may be omitted only when exactly one resource is registered for the concrete model. An explicit key must still match that model and its canonical storage, query scope, and actor policy. TranslationMutationPolicy::OwningServiceOnly reserves mutations for the owning domain service; generic TranslationWriter rejects them. Domain services may use the model's cast and storage seams inside their own authorized workflow.

### Direct store transaction requirement

While `TranslationWriter::sync()` and `TranslationWriter::deleteLocale()` open and manage their own transaction on the model's actual connection, direct store mutations on `RelatedTranslationStore` and `SelfTranslationStore` (`upsert()`, `delete()`, and `deleteExcept()`) require the caller to already hold an active transaction on `$owner->getConnection()`:

    $owner->getConnection()->transaction(static function () use ($store, $owner): void {
        $definition = $owner->translationDefinition();
        $store->upsert($owner, $definition, 'bg', ['title' => 'Заглавие']);
        $store->delete($owner, $definition, 'en-GB');
    });

Calling a direct store mutation outside an active transaction on `$owner->getConnection()` fails closed with `Nvl\Support\Ownership\Exceptions\OwnershipViolation` (`Translation writes require their actual source transaction.`). Direct `upsert()`, `delete()`, and `deleteExcept()` normalize and validate every locale against the model definition and reject unsupported or malformed locales; `upsert()` also accepts only declared translated fields.

## Catalog reads

TranslationResourceGatherer returns native arrays, not package DTOs:

    $summaries = $gatherer->summaries($user);
    $page = $gatherer->gather('articles', $user, [
        'search' => 'draft',
        'missing_locale' => 'bg',
        'page' => 1,
        'per_page' => 25,
    ]);
    $record = $gatherer->find('articles', $article->getKey(), $user);

Queries are bounded by the resource's allowed columns, stable order, and maximum page size. Related and grouped-row storage yield one logical resource per record. The host owns HTTP parsing, controllers, Actions, Data objects, and frontend types. This package does not register their providers or expose a generic HTTP mutation endpoint.

For ordinary filtered resources, summaries compute the logical total and exact locale coverage in one aggregate data query, preserving related-row policies, self-row visibility and owner partitions. Fresh schema and authority probes remain separate. Host scopes with grouping, HAVING, distinct projections, limits, offsets or locks retain their existing total-plus-per-locale counting semantics; their data-query count still grows with the declared locale list. No summary or admission result is cached across operations.

## Consumer HTTP locale adapter

The host chooses how query, stored preference, session, and cookie values select a request locale. A complete consumer-owned middleware example and its precedence/restoration tests live in `tests/Fixtures/Consumer/HandleContentLocale.php` in the source checkout and `tests/Feature/HandleContentLocaleMiddlewareTest.php` in the source checkout. Copy or adapt it into the application's HTTP layer and keep its `consumer.content_locale.*` settings in the application. Translatable publishes no middleware class or HTTP settings and has no direct Symfony HTTP requirement.

Bind `Nvl\Translatable\Contracts\ContentLocalePreferenceResolver` to supply a stored preference without that middleware. When no content locale was set explicitly, `ContentLocale::get()` and model reads use a supported preference before the application locale. The resolver runs on every such read, so keep it cheap and free of side effects.

## Locale and diagnostics

ContentLocale is scoped to request/job context. Explicit locale arguments override it. Fallback returns the configured candidate when a locale or value is missing; callers can inspect TranslationResolution to distinguish missing, null, and fallback. Native Ownership context restoration also restores the content locale.

Run `php artisan nvl:translatable:doctor --strict` to inspect registered resources and schema. Use `php artisan nvl:translatable:gather --json` for a command-line catalog. `nvl:translatable:gather` executes as `SystemActor::Background` and enforces authorization: because the default `TranslationResourceAuthorizer` denies all operations, the host must bind `TranslationResourceAuthorizer` (or configure a per-resource `authorization` callback) permitting `SystemActor::Background` for `TranslationResourceAbility::Report` (summaries) and `TranslationResourceAbility::List` (resource records) before running the command. The package tests cover related and grouped storage, revisions, fallback, native owner isolation, adoption, queue restoration, and malformed envelopes.

See [UPGRADING.md](UPGRADING.md) for the 7.x contract change and [SECURITY.md](SECURITY.md) for admission requirements.

Shared [service contracts, model extensions and composition](https://github.com/nvl-laravel-suite/laravel-suite/blob/main/docs/consumer-api.md) apply alongside the package-specific rules above.

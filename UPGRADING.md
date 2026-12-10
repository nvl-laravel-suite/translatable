# Upgrading NVL Translatable

## 8.0.0

Translatable 8.x targets PHP 8.4, Laravel 13, and `nvl/core:^8.0`. Its development suite uses Testbench 11. Upgrade the selected dependency closure together to `^8.0`.

- `nvl/ownership` integration has been removed; enforce record-level authorization in `TranslationResourceAuthorizer` (and Core's optional `SoftOwnership` helper where needed).
- Direct `RelatedTranslationStore` and `SelfTranslationStore` mutations outside an active source transaction now throw `TranslatableException`.

## Historical 7.x notes

Registered resource reads and translation preloads use the writer connection to enforce current visibility when read replicas lag. Existing storage strategies, scopes and bounded batch loading remain in place; this requires no schema migration.

## Host mutation workflow

Replace package Action/DTO calls and immediate model write conveniences with a consumer-owned workflow that resolves a registered model and a persisted actor. Obtain the current revision with TranslationResourceVersioner::version(), then call TranslationWriter::sync() or TranslationWriter::deleteLocale() with that expected version. Both methods lock the canonical owner and resource, apply host authorization, and own their transaction. No implicit system actor or version is supplied. For a model registered under multiple resource keys, pass the exact key. It still enforces the model, storage, query scope, and actor policy.

    $version = $versioner->version($article);
    $article = $writer->sync($article, ['bg' => ['title' => 'Заглавие']], $user, $version);
    $writer->deleteLocale($article, 'bg', $user, $versioner->version($article));

Patch is the default. Pass TranslationSyncMode::Replace to delete omitted locales. Explicit null remains distinct from omission. Central writes to TranslationMutationPolicy::OwningServiceOnly resources are refused; their owning service controls its domain workflow and may use the existing model/storage extension seams.

The removed public operations are SyncTranslationResourceAction, DeleteTranslationResourceLocaleAction, their contracts and package Data classes, TranslationResourceQuery, TranslationWriter::upsert(), patch(), replace(), and delete(), plus immediate SelfTranslatable setTranslation(), cloneTranslation(), and deleteTranslation(). Consumers own HTTP, controllers, Actions, Data objects, and frontend types. Do not retain a package facade around retired methods.

Move the old `HandleContentLocale` middleware and its query/session/cookie settings into the host application. The source repository's `tests/Fixtures/Consumer/HandleContentLocale.php` is a working example using `consumer.content_locale.*` configuration. The package no longer publishes middleware code or `nvl-translatable.middleware` defaults, so the manifest no longer needs Symfony HTTP as a direct runtime dependency.

## Catalog and policy

TranslationResourceGatherer::summaries(), gather(), and find() take an Authenticatable or SystemActor and return native arrays or a paginator of arrays. Pass a validated native query array to gather() with search, missing_locale, page, and per_page keys. The default authorizer denies all; bind TranslationResourceAuthorizer to allow each ability. Background enum actors require an explicit host decision; ordinary model actors must be persisted.

Ordinary filtered summary resources now aggregate their logical total and all declared locale counts in one writer-side data query. Owner admission, related translation policies, self-row visibility, soft deletion and exact locale matching remain in the SQL predicates; schema and authority checks remain fresh. Scopes using grouping, HAVING, distinct, limits, offsets or locks keep the prior per-locale count behavior to preserve their existing aggregate semantics. Result shapes and unavailable/metadata-only behavior are unchanged. Doctor and locale-registry diagnostics now name the canonical `nvl-translatable.*` option keys.

A resource may be registered by host configuration or TranslationResourceRegistry::register(). The old LegacyTranslationOwnership and Tenancy provider path is retired. Do not infer authority from tenant-named column names; enforce record access in `TranslationResourceAuthorizer`.

## Storage and release checks

Related-table and grouped self-row schemas remain supported. Keep locale uniqueness, owner partition keys, parent foreign keys, and soft-delete behavior. Review version preconditions, fallback, locale normalization, and owner-specific query scopes when porting tests. TranslationDoctor reports native readiness and schema findings.

Reject now refuses a deleted blocker even without a unique index. Add a complete owner+locale unique index. Previously, Reject also inserted a fresh row beside a deleted one when an active-only index allowed it; a table that relies on that history behavior must now declare `deletedRowPolicy: RelatedTranslationDeletedRowPolicy::KeepHistory`.

When moving a table to KeepHistory, add the active-only unique index (`WHERE deleted_at IS NULL`) first, then drop the old complete owner+locale unique index in the same host migration. Doctor now reports a KeepHistory table that still has the complete index and names it, because that index makes recreating a soft-deleted locale fail.

A model observer that returns false from `saving`, `creating` or `updating` for a translation row now aborts the write with `TranslatableException`, and `TranslationWriter` rolls back every locale in the batch without dispatching its event. Hosts that vetoed one locale to skip it must filter that locale out of the payload instead.

When a self-row definition explicitly enables `allowDeletingLastTranslation`, a final delete or empty Replace removes the live group. Empty Replace returns a group identity with an empty relation, marked non-persisted after hard deletion or trashed after soft deletion; its event carries the terminal revision. The default remains final-row protection.

Install a fresh standalone application from the package's runtime dependency closure to verify that Data, TypeScript, HTTP extras, and Tenancy are absent. Rebuild configuration caches and restart long-lived workers after changing resource registration or adoption.

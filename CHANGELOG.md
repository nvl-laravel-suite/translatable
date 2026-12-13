# Changelog


All notable changes to `nvl/translatable` are documented here.

## [Unreleased]

## [8.1.0] - 2026-12-13

<!-- NVL GENERATED CHANGES START -->
### Changed

- align nvl/activity and all remaining packages with PostgreSQL morph safety, --json doctors, and extendable factories
<!-- NVL GENERATED CHANGES END -->

## [8.0.2] - 2026-12-10

<!-- NVL GENERATED CHANGES START -->
### Changed

- respect explicit model fallbackLocales without appending global fallbacks
<!-- NVL GENERATED CHANGES END -->

## [8.0.1] - 2026-12-10

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden all 26 packages, sync v8 docs and Boost skills for production
<!-- NVL GENERATED CHANGES END -->

## [8.0.0] - 2026-12-09

### Breaking Changes

- Advance to NVL Light family 8.0.0 and remove multi-tenant `nvl/ownership` isolation, adoption adapters, and `HasOwnership` model coupling.

## [7.5.1] - 2026-12-07

### Changed

- `RelatedTranslationDefinition` now defaults `$deletedRowPolicy` to `RelatedTranslationDeletedRowPolicy::Restore` instead of `Reject` so soft-deleting a related translation row does not permanently block recreating that locale; consumers requiring strict blocking or historical rows can still declare `Reject` or `KeepHistory` explicitly.

### Fixed

- `RelatedTranslationStore::delete()`, `RelatedTranslationStore::deleteExcept()`, `SelfTranslationStore::delete()`, and `SelfTranslationStore::deleteExcept()` now normalize and validate every locale against the model definition (`assertLocale()`), preventing unnormalized locale tags (such as `en_gb` or `EN`) from missing the target row or causing `deleteExcept()` to delete rows meant to be kept.
- `RelatedTranslationStore` now also honors `RelatedTranslationDeletedRowPolicy::Restore` in its unique-constraint conflict recovery path.
- `nvl:translatable:gather` now catches `TranslationResourceException`, returns a non-zero exit code with actionable guidance naming `TranslationResourceAuthorizer` and `SystemActor::Background` when authorization is denied (including under the default deny-all authorizer), and documents its background-actor authorization requirement in command help.

### Documentation

- Documented the active source-connection transaction requirement (`$owner->getConnection()->transaction(...)`) for direct `RelatedTranslationStore` and `SelfTranslationStore` mutations (`upsert()`, `delete()`, `deleteExcept()`), the default `Restore` deleted-row policy, and the `TranslationResourceAuthorizer` requirement for `nvl:translatable:gather` across `README.md`, PHPDocs, and Boost skills/guidelines.

<!-- NVL GENERATED CHANGES START -->
### Changed

- Wave 4 correctness, security, and skill fixes across 8 packages
<!-- NVL GENERATED CHANGES END -->

## [7.5.0] - 2026-11-17

### Fixed

- Batched eager loading of owned related translations admits a canonical owner whose integer key or `owner_scope_key` the driver returns as a numeric string while the loaded model holds an integer (or the reverse), instead of rejecting it as stale. Distinct textual keys such as `070` and `70` still differ.
- `TranslationWriter::sync` rejects a payload whose strings or keys contain a NUL byte with `TranslatableException` before any write. PostgreSQL truncated such a value at the NUL in a text column and failed a jsonb column with SQLSTATE 22P05, aborting the caller's transaction.

<!-- NVL GENERATED CHANGES START -->
### Changed

- consumer-audit fixes across the suite, UTC timestamps, core/forms release ordering
<!-- NVL GENERATED CHANGES END -->

## [7.4.0] - 2026-11-17

### Changed

- Require `nvl/core` 7.3.0, whose `TestServiceHosts` the package test fixtures use for disposable database and Redis hosts.

<!-- NVL GENERATED CHANGES START -->
### Changed

- native-only fixtures, storage-aware PostgreSQL filters, core 7.3 floors
<!-- NVL GENERATED CHANGES END -->

## [7.3.0] - 2026-11-17

### Changed

- Doctor now fails a KeepHistory definition whose table still has a complete unique index on (owner_scope_key, owner foreign key, locale) or (owner foreign key, locale) beside the active-only index, and names that index, including a PostgreSQL index left ready but invalid by a failed concurrent build. Such an index blocked recreating a soft-deleted locale.

### Fixed

- Self-translation writers lock the whole group, soft-deleted rows included, in primary-key order before reselecting the representative row. Writers entering one group through different locale rows now queue instead of deadlocking on PostgreSQL (40P01).
- A model observer that vetoes a translation save now throws `TranslatableException` and rolls back the whole locale batch. Previously earlier locales committed and `TranslationResourceSynced` still fired.

<!-- NVL GENERATED CHANGES START -->
### Changed

- implement the Final spec audit for one release
<!-- NVL GENERATED CHANGES END -->

## [7.2.0] - 2026-11-16

### Changed

- Deleted-row policy is enforced without relying on a unique-index error: `Reject` now refuses a soft-deleted blocker even without a unique index, and several active rows for one owner and locale throw "Several active translation rows match the same owner and locale."

### Added

- `RelatedTranslationDeletedRowPolicy::KeepHistory` keeps soft-deleted locale rows as history and adds a fresh active row; use it with an active-only unique index. Doctor accepts and requires that `deleted_at IS NULL` index for KeepHistory definitions.

### Fixed

- Search supports host text matchers that return a new builder.

<!-- NVL GENERATED CHANGES START -->
### Changed

- adoption flow, PostgreSQL proof, release health and 7.2 floors
<!-- NVL GENERATED CHANGES END -->

## [7.1.0] - 2026-11-16

### Highlights

- Join an exact related locale for query projections, define how related rows are handled on deletion, and match translated text literally.

<!-- NVL GENERATED CHANGES START -->
### Changed

- close NVL consumer adoption and portability gaps
- require Core 7.1 for packages using the text matcher
- Merge pull request #21 from nicolasvlachos/codex/consumer-postgresql-validation
<!-- NVL GENERATED CHANGES END -->

## [7.0.2] - 2026-11-13

### Fixed

- Honor configured database connections and table prefixes during `TranslationDoctor` schema and index inspection without aborting surrounding PostgreSQL transactions.

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden package runtime safety, PostgreSQL portability and test performance
<!-- NVL GENERATED CHANGES END -->

## [7.0.1] - 2026-11-11

### Fixed

- An explicit `nvl-translatable.locales` catalogue without explicit `default_locale`/`fallback_locales` no longer throws `InvalidLocaleException` on every read when the application locales are outside it: derived fallbacks are limited to supported locales and the derived default falls back to the first supported locale. Explicitly configured values are still validated strictly.
- Loaded related translation rows are admitted when the driver returns an integer owner key as a numeric string (for example with `PDO::ATTR_STRINGIFY_FETCHES`), matching the self-row store.
- Owned related and self-row writes, batch preloads and version tokens also accept an integer owner or group key that the driver returns as a numeric string; previously a freshly created owner failed with "The canonical translation owner identity has changed." or a stale-version refusal on such drivers. Version tokens of resources whose string key is a canonical integer change once.
- `RelatedTranslationStore::upsert()` and `SelfTranslationStore::upsert()` now normalize and validate the locale against the definition and reject attribute keys that are not declared translated fields (`InvalidLocaleException`, `InvalidTranslatableFieldException`) instead of writing them. Structural keys such as `locale`, the group or owner key and ownership columns were already overwritten by server-derived values and are now refused.
- A bound `ContentLocalePreferenceResolver` is now consulted: `ContentLocale::get()`, the new `ContentLocale::preferred()` and model reads without an explicit locale use a supported application-owned preference after an explicitly set content locale and before the application locale. The default binding returns no preference, so behavior is unchanged without a host resolver.
- `ContentLocale::isEnglish()` and `isBulgarian()` are deprecated in favour of `is()` and no longer assume those locales are part of the configured catalogue.
- A related translation write admits its locked owner identity once per locale batch, and unowned relation scoping probes owner and translation storage in one batch; the locale registry normalizes the configured catalogue only when it changes.

<!-- NVL GENERATED CHANGES START -->
### Changed

- share storage probes per request and correct preload checks
<!-- NVL GENERATED CHANGES END -->

## [7.0.0] - 2026-11-03

- Adopt the reviewed NVL 7 family for PHP 8.4+ and Laravel 13, with compatible required and optional NVL peers. Review the package upgrade guide before deployment.

### Changed

- Adopt the coordinated 7.x native service/model contract; consumer Actions, DTOs and HTTP delivery remain host-owned. Review [UPGRADING.md](UPGRADING.md) for the removed compatibility surface and migration requirements.

### Fixed

- Aggregate ordinary related/self summary coverage in one data query while preserving visibility and owner predicates; retain legacy count semantics for scopes that reshape aggregation.
- Name canonical `nvl-translatable.*` options in Doctor and locale-registry diagnostics.
- Keep canonical owner and self-group lock acquisition constant across multi-locale writes through store-owned batches, retaining transaction, admission and revision checks.
- Distinguish explicit null comparisons from omitted values in both related and self `whereTranslated` scopes, including shorthand calls with a named locale.

## [6.0.0] - 2026-10-20

### Changed

- Integrate configured translation models and inherited native ownership with canonical parent checks. Preserve translation storage strategies, locale/fallback semantics and native keys.
- Align required/development NVL peers on `^6.0`, optional peer conflicts on major 6, and `dev-main` on `6.x-dev`. Review [UPGRADING.md](UPGRADING.md) before rollout.

## [5.0.1] - 2026-10-08

### Changed

- Correct published-family verification and adoption guidance for local Dagger CI; runtime contracts are unchanged.


## [5.0.0] - 2026-10-08

### Changed

- Both resource workflows gain focused contracts. Authorizer and locale-preference defaults retain host bindings; scoped locale behavior and host-owned translation definitions remain native. Document contract substitution and truthful host fixtures in Testing your app.
- Classify the supported consumer PHP surface with explicit source annotations and restrict package model handles to declared identity and in-memory read fields; preserve existing workflow behavior and concrete signatures.
- Adopt lockstep major 5 with required and development NVL peer floors of `^5.0`.
- Use canonical config/env inputs and preserve host locale catalogs and scoped content locale boundaries.
- Review [UPGRADING.md](UPGRADING.md) before adopting the new names and infrastructure boundaries.

## [2.2.1] - 2026-09-26

### Documentation

- Clarify public support, contribution, and private security reporting paths.

## [2.2.0] - 2026-09-25

### Changed

- Prepare `nvl/translatable` for independent Composer and Git publication; require `nvl/core` for shared Support and Data services.

## [2.0.1] - 2026-09-22

### Added

- Added opt-in tenant ownership declarations and tenant-only or mixed-catalog
  partitions for both translation strategies, with fail-closed reads, writes,
  loaded relations, central resources, and optimistic versions.
- Added real database-worker, failed-envelope, separate-process
  PostgreSQL/Redis race, and standalone Composer archive coverage.

### Changed

- Documented transaction ownership, loaded-model lifetime, disabled legacy
  compatibility, and the raw-SQL ownership trust boundary.

### Fixed

- Exclude soft-deleted self-translation rows from locale fallback and central
  resource reads, search, coverage, and missing-locale queries. Apply explicit
  visibility filters before `locale()`, including `withTrashed()` and
  `onlyTrashed()`. Preserve locale selection from model global scopes.
- Restore an existing deleted locale row on self-translation writes, retaining
  its primary key and omitted translated fields while refreshing shared fields.
  Custom deleted-at columns and final-active-locale protection are supported.

## [2.0.0] - 2026-08-29

### Changed

- Kept typed translation definitions, traits, scopes, resolvers, and writers on
  opted-in consumer/domain models as an explicit Suite 2.0 model-query
  exception; package-owned domain mutations remain Action-owned.

## [1.0.5] - 2026-08-12

### Changed

- Released unchanged under the suite's shared version.

## [1.0.2] - 2026-08-12

- Clamped gather-command page sizes to each registered resource maximum so
  oversized consumer input remains bounded instead of failing at runtime.
- Added consumer-contract coverage for serializable resource configuration,
  CLI output, diagnostics, locale policy, payload bounds, and both storage
  strategies; removed obsolete empty release directories.
- Added `RelatedTranslationDefinition` and `SelfTranslationDefinition` as
  typed, immutable model-level declarations.
- Promoted grouped same-table translations to a first-class storage strategy
  with logical group identity, whitelisted fields, shared-field copying,
  deterministic scopes, bounded writes, and final-row protection.
- Added explicit exact-only, configured, and any-available fallback policies.
- Added strategy-aware gathering, coverage, optimistic concurrency, central
  synchronization, deletion, and after-commit events.
- Made central mutations use and lock the registered model's connection and
  reject cross-connection related resources.
- Added race-safe locale creation, recursively canonical version hashes, and
  globally configurable payload limits.
- Added `nvl:translatable:doctor` for configuration, schema, index, foreign-key,
  connection, and table diagnostics.
- Added the storage strategy to public resource summary DTOs and generated
  TypeScript declarations.
- Migrated built-in package consumers to `defineTranslations()`.
- Retained `TranslatableOptions` and `SelfTranslatableOptions` as compatibility
  adapters.
- Standardized related model-localization tables on the
  `<owner_table>_i18n` convention.
- Hardened declarations against locale, foreign-key, group-key, shared-field,
  and primary-key collisions.
- Added progressive parent-locale fallback for multi-segment locale tags.
- Enforced model locale overrides as strict subsets of the global locale
  catalog and aligned global fallback chains with locale parents and defaults.
- Made self-row identity immutable and its convenience mutations
  transaction-, lock-, retry-, and loaded-state-aware.
- Added configurable deadlock retries for central mutations and authorization
  before mutation-policy disclosure.
- Made configured resources, payload shapes, locale catalogs, fallback
  settings, and middleware settings fail explicitly when malformed.
- Expanded diagnostics to cover resource metadata columns, transaction
  retries, middleware configuration, and exact custom owner-key references.
- Added stable pagination tie-breakers, cross-connection direct-write
  rejection, and recursively canonical object-shaped version values.
- Enforced grouped-row structural invariants when model events are muted or
  later listeners mutate structural fields,
  rejected Eloquent-managed translation columns, and made related locale
  inventories normalized and deterministic.
- Completed the integration documentation and agent guidance with executable
  UUID model examples, explicit schema ownership, registry configuration,
  middleware precedence, security boundaries, and an audit workflow.

## [1.0.0] - 2026-08-08

- Added explicit dedicated-row model translations and deterministic locale fallback.
- Added request/job-scoped locale state with lifecycle isolation.
- Added a central typed resource registry, gather and coverage DTOs, authorization, revisions, and after-commit events.
- Removed magic property access, compatibility hydration, cache no-ops, aliases, and HTTP concerns.

<?php

declare(strict_types=1);

namespace Nvl\Translatable\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\UniqueConstraintViolationException;
use Nvl\Translatable\Contracts\SelfTranslatableModel;
use Nvl\Translatable\Exceptions\TranslatableException;
use Nvl\Translatable\SelfTranslationDefinition;

/**
 * Persists and retrieves locale rows grouped in a resource table itself.
 *
 * @api
 */
final readonly class SelfTranslationStore
{
    public function __construct(private TranslationIdentityGuard $identityGuard) {}

    /**
     * Create or update one grouped locale row using a race-safe unique-key lookup.
     *
     * Callers must already hold an active transaction on `$owner->getConnection()`;
     * otherwise `TranslatableException` is thrown. `TranslationWriter` opens that transaction automatically.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function upsert(
        Model&SelfTranslatableModel $owner,
        SelfTranslationDefinition $definition,
        string $locale,
        array $attributes,
    ): Model {
        $definition = $this->canonicalDefinition($owner, $definition);
        $canonicalOwner = $this->lockOwner($owner, $definition);

        return $this->upsertForOwner($canonicalOwner, $definition, $locale, $attributes);
    }

    /**
     * Persist a locale batch under the canonical owner lock, which also locks the whole group.
     *
     * @param  array<string, array<string, mixed>>  $translations
     *
     * @internal
     */
    public function upsertMany(Model&SelfTranslatableModel $owner, SelfTranslationDefinition $definition, array $translations): void
    {
        $definition = $this->canonicalDefinition($owner, $definition);
        $canonicalOwner = $this->lockOwner($owner, $definition);
        foreach ($translations as $locale => $attributes) {
            $this->upsertForOwner($canonicalOwner, $definition, $locale, $attributes);
        }
    }

    /**
     * Delete every grouped locale row outside the supplied locale set.
     *
     * Callers must already hold an active transaction on `$owner->getConnection()`.
     * Every locale in `$locales` is normalized and validated against the definition.
     *
     * @param  list<string>  $locales
     */
    public function deleteExcept(
        Model&SelfTranslatableModel $owner,
        SelfTranslationDefinition $definition,
        array $locales,
    ): void {
        $definition = $this->canonicalDefinition($owner, $definition);
        $canonicalOwner = $this->lockOwner($owner, $definition);
        $locales = array_values(array_unique(array_map($definition->assertLocale(...), $locales)));

        if ($locales === [] && ! $definition->allowDeletingLastTranslation) {
            throw new TranslatableException(
                'A self-translatable resource must retain at least one locale row.',
            );
        }

        $query = $this->groupQuery($canonicalOwner, $definition);
        $rows = (clone $query)->lockForUpdate()->get([$definition->localeKey]);

        if (! $definition->allowDeletingLastTranslation
            && $rows->whereIn($definition->localeKey, $locales)->isEmpty()) {
            throw new TranslatableException(
                'A self-translatable resource must retain at least one locale row.',
            );
        }

        if ($locales !== []) {
            $query->getQuery()->whereNotIn($definition->localeKey, $locales);
        }

        $query->delete();
    }

    /**
     * Delete one grouped locale row while preserving the required final row.
     *
     * Callers must already hold an active transaction on `$owner->getConnection()`.
     * The locale is normalized and validated against the definition.
     */
    public function delete(
        Model&SelfTranslatableModel $owner,
        SelfTranslationDefinition $definition,
        string $locale,
    ): bool {
        $definition = $this->canonicalDefinition($owner, $definition);
        $canonicalOwner = $this->lockOwner($owner, $definition);
        $locale = $definition->assertLocale($locale);
        $query = $this->groupQuery($canonicalOwner, $definition);
        $rows = (clone $query)->lockForUpdate()->get();

        if (! $rows->contains($definition->localeKey, $locale)) {
            return false;
        }

        if (! $definition->allowDeletingLastTranslation && $rows->count() <= 1) {
            throw new TranslatableException(
                'The final locale row of a self-translatable resource cannot be deleted.',
            );
        }

        return $query->where($definition->localeKey, $locale)->delete() > 0;
    }

    /**
     * Return every grouped locale row for one logical resource.
     *
     * @return Collection<int, covariant Model>
     */
    public function rows(Model&SelfTranslatableModel $owner): Collection
    {
        $definition = $owner->translationDefinition();
        $identity = [$definition->groupKey => $owner->translationResourceKey()];
        if ($owner->relationLoaded('translations')) {
            $rows = $owner->getRelation('translations');
            if ($rows instanceof Collection) {
                foreach ($rows as $row) {
                    if ($row::class !== $owner::class || $row->getTable() !== $owner->getTable()
                        || $row->getConnection() !== $owner->getConnection()) {
                        throw new TranslatableException('Loaded translations do not use canonical group storage.');
                    }
                    foreach ($identity as $column => $value) {
                        if (! $this->identityGuard->sameIdentity($row->getAttribute($column), $value)
                            || ! $this->identityGuard->sameIdentity($row->getRawOriginal($column), $value)) {
                            throw new TranslatableException('Loaded translations do not belong to the canonical group.');
                        }
                    }
                }

                return $rows;
            }
        }
        $query = $owner->newQuery();
        foreach ($identity as $column => $value) {
            $query->getQuery()->where($column, $value);
        }
        $query->orderBy($definition->localeKey);

        return $query->get();
    }

    /**
     * Write one declared locale and field set while this store's aggregate operation owns the group locks.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function upsertForOwner(Model&SelfTranslatableModel $canonicalOwner, SelfTranslationDefinition $definition, string $locale, array $attributes): Model
    {
        $locale = $definition->assertLocale($locale);
        foreach (array_keys($attributes) as $field) {
            $definition->assertTranslatableField($field);
        }
        $shared = [];

        foreach ($definition->sharedFields as $field) {
            $shared[$field] = $canonicalOwner->getAttribute($field);
        }

        $identity = [
            $definition->groupKey => $canonicalOwner->translationResourceKey(),
            $definition->localeKey => $locale,
        ];
        $translation = Model::unguarded(
            fn (): Model => $this->firstOrCreate(
                $canonicalOwner,
                $identity,
                [...$shared, ...$attributes],
            ),
        );

        foreach ([...$shared, ...$attributes, ...$identity] as $field => $value) {
            $translation->setAttribute($field, $value);
        }

        if (method_exists($translation, 'trashed')
            && method_exists($translation, 'restore')
            && $translation->trashed()) {
            if (! $translation->restore()) {
                throw new TranslatableException('The grouped translation row could not be restored.');
            }
        } elseif ($translation->isDirty() && $translation->save() !== true) {
            throw new TranslatableException('A model observer interrupted saving the grouped translation row.');
        }

        return $translation;
    }

    /**
     * Find or create a grouped row while containing unique-key races in a savepoint.
     *
     * @param  array<string, mixed>  $identity
     * @param  array<string, mixed>  $values
     */
    private function firstOrCreate(
        Model&SelfTranslatableModel $owner,
        array $identity,
        array $values,
    ): Model {
        $query = $owner->newQuery()->withoutGlobalScope(SoftDeletingScope::class);

        if (($translation = $this->find($query, $identity)) instanceof Model) {
            return $translation;
        }

        try {
            return $owner->newQuery()->withSavepointIfNeeded(
                static function () use ($owner, $identity, $values): Model {
                    $translation = $owner->newInstance();

                    foreach ([...$values, ...$identity] as $field => $value) {
                        $translation->setAttribute($field, $value);
                    }

                    if ($translation->saveOrFail() !== true) {
                        throw new TranslatableException('A model observer interrupted saving the grouped translation row.');
                    }

                    return $translation;
                },
            );
        } catch (UniqueConstraintViolationException $exception) {
            $translation = $this->find(
                $owner->newQuery()->withoutGlobalScope(SoftDeletingScope::class)->useWritePdo(),
                $identity,
            );

            return $translation ?? throw $exception;
        }
    }

    /**
     * Find one row through dynamically declared, validated identity columns.
     *
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $identity
     */
    private function find(Builder $query, array $identity): ?Model
    {
        foreach ($identity as $column => $value) {
            $query->getQuery()->where($column, $value);
        }

        return $query->first();
    }

    /**
     * Bind mutation metadata to the owner's complete canonical definition.
     */
    private function canonicalDefinition(
        Model&SelfTranslatableModel $owner,
        SelfTranslationDefinition $supplied,
    ): SelfTranslationDefinition {
        $canonical = $owner->translationDefinition();

        if (get_mangled_object_vars($canonical) !== get_mangled_object_vars($supplied)) {
            throw new TranslatableException(
                'Self-translation mutations require the owner canonical definition.',
            );
        }

        return $canonical;
    }

    /**
     * Reload the canonical representative before mutating its immutable group.
     */
    private function lockOwner(
        Model&SelfTranslatableModel $owner,
        SelfTranslationDefinition $definition,
    ): Model&SelfTranslatableModel {
        $canonicalOwner = $this->identityGuard->lockOwner($owner, $definition);

        if (! $canonicalOwner instanceof SelfTranslatableModel) {
            throw new TranslatableException('The canonical self-translation owner is invalid.');
        }

        return $canonicalOwner;
    }

    /**
     * Build the canonical group query while retaining every ordinary scope.
     *
     * @return Builder<Model>
     */
    private function groupQuery(
        Model&SelfTranslatableModel $owner,
        SelfTranslationDefinition $definition,
    ): Builder {
        $query = $owner->newQuery();
        $query->getQuery()->where($definition->groupKey, $owner->translationResourceKey());

        return $query;
    }
}

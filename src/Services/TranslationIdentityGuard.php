<?php

declare(strict_types=1);

namespace Nvl\Translatable\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Nvl\Translatable\Exceptions\TranslatableException;
use Nvl\Translatable\RelatedTranslationDefinition;
use Nvl\Translatable\SelfTranslationDefinition;
use Nvl\Translatable\TranslationDefinition;

/**
 * Guards canonical translation owner identity and transactional locking.
 *
 * @internal
 */
final readonly class TranslationIdentityGuard
{
    /** Reload immutable structural facts under their actual source transaction lock. */
    public function lockOwner(Model $owner, TranslationDefinition $definition): Model
    {
        if ($owner->getConnection()->transactionLevel() < 1) {
            throw new TranslatableException('Translation writes require their actual source transaction.');
        }

        $identity = [$owner->getKeyName()];
        if ($definition instanceof SelfTranslationDefinition) {
            $identity = [...$identity, $definition->groupKey, $definition->localeKey];
        } elseif ($definition instanceof RelatedTranslationDefinition) {
            $identity[] = $definition->ownerKey;
        }

        if ($owner->isDirty($identity)) {
            throw new TranslatableException('Translation structural identity is immutable.');
        }

        $key = $owner->getRawOriginal($owner->getKeyName());
        if (! $owner->exists || (! is_string($key) && ! is_int($key))) {
            throw new TranslatableException('Translation locking requires a persisted native identity.');
        }

        if ($definition instanceof SelfTranslationDefinition) {
            $this->lockSelfGroup($owner, $definition);
        }

        $persisted = $owner->newQuery()
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->whereKey($key)
            ->lockForUpdate()
            ->first();

        if (! $persisted instanceof Model) {
            throw new TranslatableException('The canonical translation owner is unavailable.');
        }

        foreach ($identity as $field) {
            if (! $this->sameIdentity($persisted->getRawOriginal($field), $owner->getRawOriginal($field))) {
                throw new TranslatableException('Persisted translation structure changed.');
            }
        }

        return $persisted;
    }

    /**
     * Lock every row of a self-translation group, soft-deleted rows included, in primary-key order.
     *
     * Writers entering one group through different locale rows then queue on the same first row instead of deadlocking.
     */
    private function lockSelfGroup(Model $owner, SelfTranslationDefinition $definition): void
    {
        $query = $owner->newQuery()->withoutGlobalScope(SoftDeletingScope::class);
        $query->getQuery()->where($definition->groupKey, $owner->getRawOriginal($definition->groupKey));
        $query->orderBy($owner->getQualifiedKeyName())->lockForUpdate()->get([$owner->getQualifiedKeyName()]);
    }

    /** Derive a deterministic logical identity hash for version tokens and preloaded collections. */
    public function identityKey(Model $owner, TranslationDefinition $definition): string
    {
        $column = match (true) {
            $definition instanceof SelfTranslationDefinition => $definition->groupKey,
            $definition instanceof RelatedTranslationDefinition => $definition->ownerKey,
            default => $owner->getKeyName(),
        };

        return hash('sha256', json_encode([
            $owner->getConnection()->getName(),
            $owner->getTable(),
            $this->canonicalKey($owner->getRawOriginal($column)),
        ], JSON_THROW_ON_ERROR));
    }

    /** Hash an integer key alike whether the driver returned it as an integer or its canonical numeric string. */
    public function canonicalKey(mixed $key): mixed
    {
        return is_string($key) && (string) (int) $key === $key ? (int) $key : $key;
    }

    /** Compare native PDO scalar representations without collapsing distinct textual keys. */
    public function sameIdentity(mixed $persisted, mixed $original): bool
    {
        if ($persisted === $original) {
            return true;
        }

        return (is_int($persisted) || is_string($persisted))
            && (is_int($original) || is_string($original))
            && (string) $persisted === (string) $original;
    }
}

<?php

declare(strict_types=1);

namespace Nvl\Translatable\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Nvl\Translatable\Contracts\TranslatableModel;
use Nvl\Translatable\RelatedTranslationDefinition;
use Nvl\Translatable\Translatable;

/** Related-table owner using the default deleted-row policy on a soft-deleting translation model. */
final class DefaultSoftDeletingRelatedOwner extends Model implements TranslatableModel
{
    use Translatable;

    protected $table = 'related_identity_owners';

    protected $fillable = ['slug'];

    protected function defineTranslations(): RelatedTranslationDefinition
    {
        return new RelatedTranslationDefinition(
            translationModel: SoftDeletingRelatedTranslation::class,
            foreignKey: 'related_identity_owner_id',
            fields: ['name', 'description'],
            locales: ['en', 'bg'],
            fallbackLocales: ['en'],
        );
    }
}

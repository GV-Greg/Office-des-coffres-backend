<?php

namespace App\Models;

use App\Casts\EncryptedModuleData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une réserve d'un PERSONNAGE (catégorie A : supprimée avec lui). `payload` chiffré : nom, objets et quantités. Aucune règle ici :
 * l'écriture vit dans App\Services\InventoryReserves.
 */
class CharacterInventoryReserve extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payload' => EncryptedModuleData::class.':array',
            'active' => 'boolean',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Character, $this> */
    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }
}

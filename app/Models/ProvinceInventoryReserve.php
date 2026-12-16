<?php

namespace App\Models;

use App\Casts\EncryptedModuleData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une réserve d'une PROVINCE (catégorie C : rattachée au poste de commissaire au commerce, transmise au successeur). `payload` chiffré :
 * nom, objets et quantités. Aucun auteur enregistré. Aucune règle ici : l'écriture vit dans App\Services\InventoryReserves.
 */
class ProvinceInventoryReserve extends Model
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

    /** @return BelongsTo<Province, $this> */
    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }
}

<?php

namespace App\Models;

use App\Casts\EncryptedModuleData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une réserve d'une VILLE (catégorie C : rattachée au poste de maire, transmise au successeur). `payload` chiffré : nom, objets et
 * quantités. Aucun auteur enregistré. Aucune règle ici : l'écriture vit dans App\Services\InventoryReserves.
 */
class CityInventoryReserve extends Model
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

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }
}

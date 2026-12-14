<?php

namespace App\Models;

use App\Casts\EncryptedModuleData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une naissance inscrite au Livre. `payload` chiffré par MODULE_DATA_KEY (espèce, nombre, nourriture, quantité prise et
 * perdue). Jamais supprimée : un retrait la date (`withdrawn_at`) et elle n'est plus comptée.
 */
class LivestockBirth extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'born_on' => 'date',
            'payload' => EncryptedModuleData::class.':array',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Province, $this> */
    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }

    /**
     * Qui l'a inscrite, NULL une fois son personnage supprimé (catégorie C). Jamais servi à un joueur.
     *
     * @return BelongsTo<Character, $this>
     */
    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    /**
     * Qui l'a retirée.
     *
     * @return BelongsTo<Character, $this>
     */
    public function withdrawnBy(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'withdrawn_by_character_id');
    }
}

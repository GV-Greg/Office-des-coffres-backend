<?php

namespace App\Models;

use App\Casts\EncryptedModuleData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Un inventaire collé de la province, daté du jour de Paris, chiffré. HISTORIQUE sans suppression : un exemplaire se
 * remplace (`active` NULL + `replaced_by_id`), jamais ne s'efface. Calqué sur MineReport. Aucune règle ici : l'écriture
 * vit dans App\Services\ProvinceInventoryRegistry.
 */
class ProvinceInventorySnapshot extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'taken_on' => 'date',
            'payload' => EncryptedModuleData::class,
            'reserves' => EncryptedModuleData::class.':array',   // NULL = l'inscription n'en dit rien ; [] = aucune réserve notée
            'active' => 'boolean',
            'replaced_at' => 'datetime',
        ];
    }

    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }

    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id');
    }

    /** L'exemplaire que celui-ci a remplacé (même jour), s'il y en a un. */
    public function replaces(): HasOne
    {
        return $this->hasOne(self::class, 'replaced_by_id');
    }
}

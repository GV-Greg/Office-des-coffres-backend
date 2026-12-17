<?php

namespace App\Models;

use App\Casts\EncryptedModuleData;
use App\Support\FinanceReportDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un bilan d'un jour inscrit au Registre financier. `payload` chiffré par MODULE_DATA_KEY (FinanceReportDocument : comptes,
 * totaux, trésorerie, cheptel). Jamais supprimé : un remplacement le passe `active` NULL et il n'est plus montré.
 *
 * @phpstan-import-type Report from FinanceReportDocument
 *
 * @property int $id
 * @property int $province_id
 * @property int|null $character_id
 * @property Carbon $reported_on
 * @property Report $payload
 * @property bool|null $active
 * @property int|null $replaced_by_id
 * @property Carbon|null $replaced_at
 * @property Carbon $created_at
 */
class FinanceReport extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'reported_on' => 'date',
            'payload' => EncryptedModuleData::class.':array',
            'active' => 'boolean',
            'replaced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Province, $this> */
    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }

    /**
     * Qui l'a inscrit, NULL une fois son personnage supprimé (catégorie C). Jamais nommé à un joueur.
     *
     * @return BelongsTo<Character, $this>
     */
    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }
}

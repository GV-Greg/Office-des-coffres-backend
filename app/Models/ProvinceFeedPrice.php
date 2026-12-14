<?php

namespace App\Models;

use App\Support\Livestock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Prix de la nourriture du cheptel d'une province, en vigueur à partir de `effective_from`. Écriture : App\Services\FeedPrices. */
class ProvinceFeedPrice extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'price_maize' => 'float',
            'price_wheat' => 'float',
            'price_marjoram' => 'float',
            'price_elderberry' => 'float',
        ];
    }

    /** @return BelongsTo<Province, $this> */
    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }

    /**
     * Auteur, NULL une fois son personnage supprimé (catégorie C). Jamais servi à un joueur.
     *
     * @return BelongsTo<Character, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'created_by_character_id');
    }

    /** @return BelongsTo<Character, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Character::class, 'updated_by_character_id');
    }

    /** @return array<string, float|null> nourriture → prix */
    public function prices(): array
    {
        return collect(Livestock::FEEDS)->mapWithKeys(fn (string $feed) => [$feed => $this->{'price_'.$feed}])->all();
    }
}

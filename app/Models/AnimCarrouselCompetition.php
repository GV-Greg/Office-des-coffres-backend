<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Une compétition du Carrousel, créée par un personnage (le Tenant). Toujours avec un compte. Catégorie C : elle survit à son Tenant,
 * close et sans lien vers lui. Aucune règle ici : tout passe par App\Services\CarrouselCompetitions.
 *
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property int|null $character_id
 * @property int|null $kingdom_id
 * @property int|null $province_id
 * @property int|null $city_id
 * @property string|null $setting
 * @property string $status
 * @property Carbon|null $closed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AnimCarrouselCompetition extends Model
{
    public const OPEN = 'open';

    public const CLOSED = 'closed';

    /** Inactivité au-delà de laquelle `anim:close-inactive` clôt une compétition. Constante, jamais config/ (incident 04/10/2026). */
    public const INACTIVITY_DAYS = 30;

    /**
     * Années pendant lesquelles une compétition SANS PERSONNAGE RATTACHÉ (compte du Tenant supprimé) reste en ligne après sa clôture.
     * Une promesse aux joueurs : la changer, c'est d'abord changer le texte de la politique.
     */
    public const RETENTION_YEARS = 10;

    /** Longueur maximale du décor (texte brut). */
    public const SETTING_MAX = 2000;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    public function isClosed(): bool
    {
        return $this->status === self::CLOSED;
    }

    /** @return BelongsTo<Character, $this> */
    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    /** @return BelongsTo<Kingdom, $this> */
    public function kingdom(): BelongsTo
    {
        return $this->belongsTo(Kingdom::class);
    }

    /** @return BelongsTo<Province, $this> */
    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }
}

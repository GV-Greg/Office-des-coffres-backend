<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Type d'activité du module Animation (`decode`, plus tard `grid`, `chicken_race`). Référentiel : la
 * clé est la clé de traduction (lang/{fr,en}/anim.php, `types.<key>`), `is_active` masque un type.
 *
 * Deux niveaux : une ligne SANS `parent_id` est une entrée du menu d'Animation (`decode`, `rewards`, `carrousel`) ; une ligne
 * qui en a un dépend d'elle (les types d'épreuves du Carrousel) et n'est jamais une entrée de menu.
 */
class AnimActivityType extends Model
{
    /**
     * Liste explicite, et non `$guarded` : avec `$guarded`, Laravel mémorise les colonnes de la table au premier remplissage. Une
     * migration ancienne sème déjà des types ; dans le même processus, une colonne ajoutée ensuite (`parent_id`) serait ignorée en silence.
     */
    protected $fillable = ['key', 'is_active', 'parent_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * L'entrée de menu dont dépend cette ligne, ou rien si elle en est une.
     *
     * @return BelongsTo<AnimActivityType, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * Les lignes qui dépendent de cette entrée de menu.
     *
     * @return HasMany<AnimActivityType, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('id');
    }

    /** @return HasMany<AnimDecodeActivity, AnimActivityType> */
    public function decodeActivities(): HasMany
    {
        return $this->hasMany(AnimDecodeActivity::class, 'activity_type_id');
    }
}

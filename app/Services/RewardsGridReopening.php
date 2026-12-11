<?php

namespace App\Services;

use App\Models\AnimRewardsGrid;

/**
 * Quand une grille des lots peut être rouverte : LA règle, partagée par le geste (`RewardsGridWorkflow::reopen`) et par
 * ce que l'écran de l'organisateur lit (`can_reopen`, `RewardsGridReader`), pour qu'un bouton ne promette jamais ce
 * que le geste refuse.
 *
 * Décisions de Greg (11/12/2026) :
 *  - une grille SANS COMPTE ne se rouvre jamais (clôture définitive) ;
 *  - une grille close SANS TIRAGE ne se rouvre jamais : l'organisateur en crée une nouvelle ;
 *  - une grille close APRÈS le tirage se rouvre (elle revient à `confirmed`, l'attribution continue), tant que
 *    l'organisateur n'a créé aucune grille plus récente — même close. Rien n'est mémorisé : si la plus récente est
 *    supprimée, l'ancienne redevient rouvrable.
 */
class RewardsGridReopening
{
    /** La clé (suffixe de `anim.api.*`) du refus, ou `null` si la grille peut être rouverte. */
    public function refusal(AnimRewardsGrid $grid): ?string
    {
        return match (true) {
            $grid->is_anonymous => 'reopen_anonymous',
            ! $grid->isClosed() => 'activity_not_closed',
            ! $grid->wasDrawn() => 'reopen_not_drawn',
            $this->hasNewerGrid($grid) => 'reopen_superseded',
            default => null,
        };
    }

    /** Une grille du même organisateur (le personnage), de n'importe quel statut, créée après celle-ci. */
    private function hasNewerGrid(AnimRewardsGrid $grid): bool
    {
        return AnimRewardsGrid::query()
            ->where('character_id', $grid->character_id)
            ->where('id', '>', $grid->id)
            ->exists();
    }
}

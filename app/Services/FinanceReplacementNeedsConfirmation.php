<?php

namespace App\Services;

use App\Models\FinanceReport;
use RuntimeException;

/**
 * Un bilan est déjà inscrit ce jour-là dans la province, avec un autre contenu, et le client n'a pas confirmé le remplacement.
 * Rendue en 409 par le contrôleur, avec la date et l'heure de l'inscription en place, jamais son auteur (Greg, Q2 de `27`).
 */
class FinanceReplacementNeedsConfirmation extends RuntimeException
{
    public function __construct(public readonly FinanceReport $existing)
    {
        parent::__construct('Remplacement du bilan financier à confirmer.');
    }
}

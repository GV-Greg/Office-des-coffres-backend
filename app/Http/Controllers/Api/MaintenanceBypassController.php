<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\BaseController;
use ErrorException;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use TypeError;

/**
 * Laissez-passer de maintenance par cookie (lot B des alertes CodeQL du frontend, décision de Greg du 06/12/2026).
 *
 * L'administrateur tape le secret de maintenance dans une page du site des joueurs ; le site l'envoie ICI, une fois, et
 * reçoit le cookie natif de Laravel (`laravel_maintenance`, HttpOnly, 12 h). Le site ne garde plus le secret nulle part :
 * ni stockage du navigateur, ni en-tête sur chaque appel.
 *
 * - Le cookie ne contient PAS le secret : une échéance et sa signature HMAC (`MaintenanceModeBypassCookie`).
 * - Accessible pendant la maintenance (`$except` du middleware), sinon la route serait elle-même fermée.
 * - 🔴 UNE SEULE réponse de refus (422), que l'Office soit ouvert ou fermé, le secret faux, absent ou mal formé : la route
 *   ne dit pas si l'Office est fermé. Comparaison en temps constant (`hash_equals`). Limiteur `maintenance-bypass`.
 * - Rien n'est journalisé de ce qui est tapé.
 */
class MaintenanceBypassController extends BaseController
{
    public function store(Request $request): JsonResponse
    {
        $expected = $this->maintenanceSecret();
        $given = $request->input('secret');

        if ($expected === null || ! is_string($given) || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['success' => false, 'message' => 'bypass_refused'], 422);
        }

        // `Secure` comme les cookies de session (réglage du serveur), à défaut selon la requête.
        $cookie = MaintenanceModeBypassCookie::create($expected)
            ->withSecure(config('session.secure') ?? $request->isSecure());

        return response()->json(['success' => true])->withCookie($cookie);
    }

    /** Le secret du mode maintenance en cours, ou `null` (Office ouvert, ou fermé sans secret). */
    private function maintenanceSecret(): ?string
    {
        $mode = app()->maintenanceMode();

        if (! $mode->active()) {
            return null;
        }

        try {
            $secret = $mode->data()['secret'] ?? null;
        } catch (ErrorException|TypeError) {
            // Le fichier a disparu entre les deux lectures (réouverture) : l'Office est ouvert.
            return null;
        }

        return is_string($secret) && $secret !== '' ? $secret : null;
    }
}

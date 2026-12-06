<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance as Middleware;

/**
 * Mode maintenance (18/11/2026).
 *
 * Branché dans bootstrap/app.php à la place du middleware de Laravel (`replace`).
 *
 * Ajouts :
 * - un **second laissez-passer, par en-tête**. Le bypass natif est un cookie posé sur le domaine de
 *   l'API (`/{secret}`), que le site des joueurs — autre origine, jetons Bearer — ne présentait pas.
 *   Le SPA envoyait donc le même secret dans `X-Maintenance-Bypass`, ce qui permet à l'administrateur
 *   d'essayer la version qui vient d'être déployée AVANT de rouvrir l'Office. ⚠️ Provisoire : retiré
 *   une fois le site des joueurs passé au cookie (ci-dessous).
 * - la route `POST /api/v1/maintenance/bypass` reste **joignable pendant la maintenance** : le site y
 *   échange le secret tapé par l'administrateur contre le cookie natif (`MaintenanceBypassController`),
 *   sans garder le secret. Le cookie natif reste aussi valable pour le panneau Blade.
 */
class PreventRequestsDuringMaintenance extends Middleware
{
    public const BYPASS_HEADER = 'X-Maintenance-Bypass';

    /**
     * The URIs that should be reachable while maintenance mode is enabled.
     *
     * @var array<int, string>
     */
    protected $except = [
        'api/v1/maintenance/bypass',
    ];

    protected function hasValidBypassCookie($request, array $data)
    {
        return $this->hasValidBypassHeader($request, $data)
            || parent::hasValidBypassCookie($request, $data);
    }

    private function hasValidBypassHeader($request, array $data): bool
    {
        $secret = $data['secret'] ?? null;
        $given = $request->header(self::BYPASS_HEADER);

        return is_string($secret) && $secret !== ''
            && is_string($given) && $given !== ''
            && hash_equals($secret, $given);
    }
}

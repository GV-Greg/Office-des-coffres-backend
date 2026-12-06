<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance as Middleware;

/**
 * Mode maintenance (18/11/2026).
 *
 * Branché dans bootstrap/app.php à la place du middleware de Laravel (`replace`).
 *
 * Ajout : la route `POST /api/v1/maintenance/bypass` reste **joignable pendant la maintenance** : le site
 * des joueurs y échange le secret tapé par l'administrateur contre le cookie natif de Laravel
 * (`MaintenanceBypassController`), sans garder le secret. Le cookie natif sert aussi au panneau Blade.
 *
 * 🔴 Il n'existe plus de laissez-passer par en-tête (`X-Maintenance-Bypass`, retiré le 06/12/2026) : le
 * site des joueurs gardait le secret pour l'envoyer à chaque appel ; il n'en garde plus rien depuis le
 * passage au cookie HttpOnly.
 */
class PreventRequestsDuringMaintenance extends Middleware
{
    /**
     * The URIs that should be reachable while maintenance mode is enabled.
     *
     * @var array<int, string>
     */
    protected $except = [
        'api/v1/maintenance/bypass',
    ];
}

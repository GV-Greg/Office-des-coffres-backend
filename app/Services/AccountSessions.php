<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Laravel\Passport\RefreshToken;

/**
 * Porte unique de ce qui suit un changement d'identifiants (11/12/2026).
 *
 * Tout chemin qui écrit un mot de passe (API et panneau) appelle `passwordChanged()` ; la confirmation d'une nouvelle
 * adresse appelle `revokeSessions()`. Un chemin ajouté sans cet appel laisserait ouvertes les sessions et les demandes
 * en attente que le changement devait fermer.
 */
class AccountSessions
{
    /**
     * Mot de passe changé ou réinitialisé : le changement d'adresse en attente et le lien de réinitialisation en attente
     * sont annulés, puis les sessions du site des joueurs sont coupées.
     */
    public function passwordChanged(User $user, ?string $keepTokenId = null): void
    {
        DB::transaction(function () use ($user, $keepTokenId): void {
            $user->forceFill(['pending_email' => null])->save();
            Password::broker()->deleteToken($user);
            $this->revokeSessions($user, $keepTokenId);
        });
    }

    /**
     * Révoque les jetons d'accès ET de rafraîchissement du compte. `$keepTokenId` garde l'appareil courant.
     *
     * 🔴 Les jetons d'accès DÉJÀ révoqués comptent : la connexion les révoque sans toucher leur jeton de
     * rafraîchissement (c'est ce qui permet plusieurs appareils), qui reste donc utilisable.
     */
    public function revokeSessions(User $user, ?string $keepTokenId = null): void
    {
        $tokens = $user->tokens()->when($keepTokenId !== null, fn ($query) => $query->whereKeyNot($keepTokenId));
        $ids = (clone $tokens)->pluck('id');

        RefreshToken::whereIn('access_token_id', $ids)->update(['revoked' => true]);
        $tokens->update(['revoked' => true]);
    }
}

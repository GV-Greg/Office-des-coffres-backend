<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\BaseController;
use App\Models\User;
use App\Notifications\EmailChanged;
use App\Notifications\PasswordChanged;
use App\Notifications\VerifyApiEmail;
use App\Notifications\VerifyEmailChange;
use App\Services\AccountDeletion;
use App\Services\AccountExport;
use App\Services\AdminNotifier;
use App\Support\LastSeen;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

class AuthController extends BaseController
{
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email'        => ['required', 'email', 'max:190', 'unique:users,email'],
            'password'     => ['required', 'string', 'min:8', 'max:190'],
            'confirmation' => ['required', 'string', 'same:password'],
        ]);

        $user = User::create([
            'email'    => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);

        $user->notify(new VerifyApiEmail());

        // Aucune ligne ne doit rester durablement à last_seen_at nul (fil politique-promesses, 02).
        LastSeen::markForRequest($request, $user);

        return response()->json([
            'success' => true,
            'message' => 'Compte créé. Vérifiez votre boîte mail pour confirmer votre adresse.',
        ], 201);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $user = User::where('email', $request->email)->first();

        // Ne pas révéler si l'email existe ou non : même réponse dans tous les cas.
        if ($user && ! $user->hasVerifiedEmail()) {
            $user->notify(new VerifyApiEmail());
        }

        return response()->json([
            'success' => true,
            'message' => "Si un compte non vérifié existe pour cet email, un nouveau lien vient d'être envoyé.",
        ]);
    }

    /**
     * Deux façons d'arriver ici, depuis le 05/10/2026 :
     * - en JSON, appelé par la page /verify-email du site des joueurs : c'est là que pointent les
     *   emails (App\Support\EmailVerificationLink) — jamais l'API, dont le domaine « admin » ferait
     *   passer l'email pour de l'hameçonnage ;
     * - en navigation directe, pour les liens envoyés avant : redirection vers le site, comme avant.
     * La signature (middleware `signed`) est vérifiée dans les deux cas.
     */
    public function verifyEmail(Request $request, int $id, string $hash, AdminNotifier $adminNotifier): RedirectResponse|JsonResponse
    {
        $user = User::find($id);

        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return $request->expectsJson()
                ? $this->sendError('Lien de vérification invalide.', [], 403)
                : redirect(config('app.frontend_url') . '/verify-email?error=invalid');
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            // Seulement à la première confirmation : un lien rejoué ne prévient pas deux fois.
            $adminNotifier->accountConfirmed($user);
        }

        // Lien signé, pas de mot de passe disponible ici : impossible de passer par le
        // password grant (#13). Jeton d'accès personnel classique à la place — pas de
        // refresh token dans ce cas précis, consommé immédiatement par le frontend
        // (setToken + checkAuth), l'utilisateur repassera par login() normalement une
        // fois ce jeton expiré.
        $token = $user->createToken('email-verification')->accessToken;

        // Route publique (hors auth:api) qui authentifie : le middleware ne la voit pas seul.
        LastSeen::markForRequest($request, $user);

        return $request->expectsJson()
            ? response()->json(['success' => true, 'access_token' => $token])
            : redirect(config('app.frontend_url') . '/verify-email?token=' . $token);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email'       => ['required', 'email'],
            'password'    => ['required', 'string'],
            'remember_me' => ['sometimes', 'boolean'],
        ]);

        $user = User::where('email', $validated['email'])->first();

        // Même coût bcrypt que l'email existe ou non : sans ça, un email inconnu répondait
        // ~100 fois plus vite, et le délai disait qui est inscrit. Hash factice mis en cache pour
        // ne pas payer un Hash::make en plus du check (inversion de l'oracle), et calculé avec
        // les rounds de la config plutôt que figés ici.
        $hash = $user?->password
            ?? Cache::rememberForever('auth.login_dummy_hash', fn () => Hash::make(Str::random(40)));

        if (! Hash::check($validated['password'], $hash) || ! $user) {
            return $this->sendError('Identifiants incorrects.', [], 401);
        }

        if (! $user->hasVerifiedEmail()) {
            return $this->sendError('Email non vérifié.', [], 403);
        }

        $user->tokens()->where('revoked', false)->get()->each->revoke();

        $tokens = $this->issuePasswordGrantTokens(
            $validated['email'],
            $validated['password'],
            $validated['remember_me'] ?? false,
        );

        if (! $tokens) {
            return $this->sendError("Émission du jeton d'accès impossible.", [], 500);
        }

        LastSeen::markForRequest($request, $user);

        return response()->json([
            'success' => true,
            ...$tokens,
            'user'    => $this->userPayload($user),
        ]);
    }

    public function refresh(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'refresh_token' => ['required', 'string'],
            'remember_me'   => ['sometimes', 'boolean'],
        ]);

        $data = $this->requestOauthToken([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $validated['refresh_token'],
            'client_id'     => config('services.passport.password_client_id'),
            'client_secret' => config('services.passport.password_client_secret'),
            'scope'         => '',
        ]);

        if (! $data) {
            return $this->sendError('Session expirée, reconnecte-toi.', [], 401);
        }

        if (! ($validated['remember_me'] ?? false)) {
            $this->shortenRefreshTokenExpiration($data['access_token']);
        }

        // Un client qui ne fait que rafraîchir son jeton est un joueur actif : route publique,
        // le compte se retrouve par le jeton tout juste émis (fil politique-promesses, E1).
        $user = Token::find($this->accessTokenId($data['access_token']))?->user;
        if ($user) {
            LastSeen::markForRequest($request, $user);
        }

        return response()->json([
            'success'       => true,
            'access_token'  => $data['access_token'],
            'refresh_token' => $data['refresh_token'],
            'expires_in'    => $data['expires_in'],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->token();

        RefreshToken::where('access_token_id', $token->id)->update(['revoked' => true]);
        $token->revoke();

        return response()->json([
            'success' => true,
            'message' => 'Déconnecté.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'user'    => $this->userPayload($request->user()),
        ]);
    }

    /**
     * Export de mes données (art. 20 RGPD — portabilité, promesse de /legal/privacy §7).
     *
     * Toujours le compte du porteur du jeton : aucun identifiant accepté en paramètre.
     * Pas de mot de passe redemandé : l'export ne détruit rien, et le jeton donne déjà accès
     * aux mêmes données via GET auth/me.
     */
    public function exportAccount(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = app(AccountExport::class)->build($user);
        $date = Carbon::now()->format('Y-m-d');

        return response()->json(
            $data,
            200,
            [
                'Content-Disposition' => "attachment; filename=\"office-des-coffres-export-{$date}.json\"",
                'Cache-Control'       => 'no-store',
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * Export de mes données au format PDF (art. 15 RGPD — accès, lisible par un humain).
     *
     * Même règle que exportAccount : toujours le compte du porteur du jeton, pas de mot de passe
     * redemandé (l'export ne détruit rien). DOMPDF génère le PDF côté serveur depuis la vue
     * Blade exports/account-export.
     */
    public function exportAccountPdf(Request $request): Response
    {
        $user = $request->user();
        $data = app(AccountExport::class)->build($user);
        $date = Carbon::now()->setTimezone('Europe/Paris');

        $logo = public_path('images/email/logo-horizontal.png');

        $pdf = Pdf::loadView('exports.account-export', [
            'logoBase64'      => base64_encode(file_get_contents($logo)),
            'generatedAt'     => $date->format('d/m/Y'),
            'generatedAtEn'   => $date->locale('en')->isoFormat('D MMMM YYYY'),
            'account'         => $data['account'],
            'characters'      => $data['characters'],
            'mandates'        => $data['mandates'],
            'inventory'       => $data['inventory'],
            'notIncludedFr'   => [
                'browser_storage' =>
                    'Vos préférences (thème, langue, consentement) et vos saisies dans les modules ' .
                    'publics (Bilan des mines, Guet) sont conservées dans votre navigateur uniquement — ' .
                    "elles ne sont pas transmises à nos serveurs et n'apparaissent donc pas ici.",
                'credentials' =>
                    'Votre mot de passe (stocké sous forme hachée, non réversible) et vos jetons de ' .
                    'connexion sont exclus de cet export pour votre sécurité.',
            ],
            'notIncludedEn'   => [
                'browser_storage' =>
                    'Your preferences (theme, language, consent) and your entries in the public modules ' .
                    '(Mine Balance, Watch) are stored in your browser only — they are not sent to our ' .
                    'servers and therefore do not appear here.',
                'credentials' =>
                    'Your password (stored as a hash, non-reversible) and your login tokens are ' .
                    'excluded from this export for your security.',
            ],
        ]);

        $filename = 'office-des-coffres-export-' . $date->format('Y-m-d') . '.pdf';

        return response($pdf->output(), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control'       => 'no-store',
        ]);
    }

    /**
     * Suppression self-service du compte (art. 17 RGPD, promesse de /legal/privacy §7).
     *
     * Le compte supprimé est toujours celui du porteur du jeton — aucun identifiant n'est
     * accepté en paramètre, il n'existe donc pas de chemin pour supprimer le compte d'un tiers.
     * Le mot de passe est redemandé : le jeton seul ne suffit pas pour une action irréversible
     * (session laissée ouverte sur un poste partagé).
     *
     * Effacement immédiat et définitif, sans rétention : c'est ce que promet la politique de
     * confidentialité, et le RGPD n'impose aucun délai de grâce.
     */
    public function destroyAccount(Request $request): JsonResponse|Response
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['password'], $user->password)) {
            return $this->sendError('Mot de passe incorrect.', [], 403);
        }

        $userId = $user->id;

        // Porte unique (AccountDeletion) : archive l'historique des postes, efface les traces sans
        // clé étrangère (jetons OAuth, password_reset_tokens), puis supprime — en une transaction.
        app(AccountDeletion::class)->deleteUser($user);

        // Trace d'audit volontairement non réidentifiante : l'id suffit à recouper une demande,
        // sans conserver d'email après un effacement demandé au titre de l'art. 17.
        Log::info("Account deleted (id={$userId})");

        return response()->noContent();
    }

    /**
     * Changement d'email self-service :
     * - vérifie le mot de passe actuel,
     * - stocke la nouvelle adresse dans pending_email,
     * - envoie un lien signé à la nouvelle adresse (account.email.verify).
     * L'email actuel ne change qu'après confirmation (confirmEmailChange).
     */
    public function updateEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'email'            => ['required', 'string', 'email', 'lowercase', 'max:255',
                                   'unique:users,email,' . $request->user()->id],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return $this->sendError('Mot de passe incorrect.', [], 403);
        }

        if (strtolower($validated['email']) === strtolower($user->email)) {
            return response()->json([
                'success' => false,
                'message' => 'Validation échouée.',
                'errors'  => ['email' => ["L'adresse email est identique à l'adresse actuelle."]],
            ], 422);
        }

        $user->update(['pending_email' => strtolower($validated['email'])]);

        $user->notify(new VerifyEmailChange($user->pending_email));

        return response()->json([
            'success' => true,
            'message' => "Un email de vérification a été envoyé à {$user->pending_email}. Cliquez sur le lien pour confirmer le changement.",
        ]);
    }

    /**
     * Confirmation du changement d'email via le lien signé :
     * - copie pending_email dans email,
     * - envoie une notification à l'ancienne adresse,
     * - révoque tous les tokens OAuth (le joueur se reconnecte avec son nouvel email).
     * Redirige vers la page de connexion du frontend.
     */
    public function confirmEmailChange(Request $request, int $id, string $hash): RedirectResponse|JsonResponse
    {
        $user = User::find($id);

        if (! $user || ! $user->pending_email || ! hash_equals(sha1($user->pending_email), $hash)) {
            return $request->expectsJson()
                ? $this->sendError('Lien de confirmation invalide ou expiré.', [], 403)
                : redirect(config('app.frontend_url') . '/verify-email-change?error=invalid');
        }

        $oldEmail = $user->email;
        $newEmail = $user->pending_email;

        $user->update([
            'email'              => $newEmail,
            'pending_email'      => null,
            'email_verified_at'  => now(),
        ]);

        // Notification à l'ancienne adresse : alerte si le changement n'est pas du propriétaire.
        // On utilise Notification::route() pour cibler directement l'ancienne adresse sans
        // modifier le modèle, dont l'email est déjà mis à jour en base.
        Notification::route('mail', $oldEmail)->notify(new EmailChanged($newEmail));

        // Révoquer TOUS les tokens OAuth : toutes les sessions antérieures sont fermées.
        $user->tokens()->where('revoked', false)->get()->each(function (Token $token) {
            RefreshToken::where('access_token_id', $token->id)->update(['revoked' => true]);
            $token->revoke();
        });

        return $request->expectsJson()
            ? response()->json(['success' => true, 'message' => 'Adresse email confirmée. Reconnectez-vous avec votre nouvelle adresse.'])
            : redirect(config('app.frontend_url') . '/login?email_changed=1');
    }

    /**
     * Changement de mot de passe self-service :
     * - vérifie le mot de passe actuel,
     * - met à jour le hash et régénère le remember_token,
     * - révoque tous les tokens OAuth sauf le courant (le joueur reste connecté).
     */
    public function updatePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password'      => ['required', 'string'],
            'password'              => ['required', 'string', 'min:8', 'max:190'],
            'password_confirmation' => ['required', 'string', 'same:password'],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return $this->sendError('Mot de passe incorrect.', [], 403);
        }

        $currentTokenId = $user->token()?->id;

        $user->update([
            'password'       => Hash::make($validated['password']),
            'remember_token' => Str::random(60),
        ]);

        // Révoquer tous les tokens SAUF le courant : le joueur reste connecté dans ce navigateur.
        $user->tokens()
            ->where('revoked', false)
            ->when($currentTokenId !== null, fn ($q) => $q->where('id', '!=', $currentTokenId))
            ->get()
            ->each(function (Token $token) {
                RefreshToken::where('access_token_id', $token->id)->update(['revoked' => true]);
                $token->revoke();
            });

        // Q5 (fil mot-de-passe-oublie) : un avis part à CHAQUE changement ; il ne bloque jamais le geste du joueur.
        try {
            $user->notify(new PasswordChanged);
        } catch (\Throwable $exception) {
            Log::warning('Avis de changement de mot de passe : envoi impossible.', ['exception' => $exception::class]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Mot de passe modifié.',
        ]);
    }

    /**
     * Passe par le password grant Passport : login()
     * garde sa propre validation (email vérifié, message d'erreur français) au lieu de
     * s'appuyer sur les erreurs génériques d'/oauth/token, puis délègue l'émission réelle
     * du couple access+refresh token à Passport plutôt que de réinventer la rotation.
     */
    private function issuePasswordGrantTokens(string $email, string $password, bool $rememberMe): ?array
    {
        $data = $this->requestOauthToken([
            'grant_type'    => 'password',
            'client_id'     => config('services.passport.password_client_id'),
            'client_secret' => config('services.passport.password_client_secret'),
            'username'      => $email,
            'password'      => $password,
            'scope'         => '',
        ]);

        if (! $data) {
            return null;
        }

        if (! $rememberMe) {
            $this->shortenRefreshTokenExpiration($data['access_token']);
        }

        return [
            'access_token'  => $data['access_token'],
            'refresh_token' => $data['refresh_token'],
            'expires_in'    => $data['expires_in'],
        ];
    }

    /**
     * Dispatch interne vers /oauth/token plutôt qu'un vrai appel HTTP sortant
     * (Http::post(config('app.url') . '/oauth/token', ...)) : ce dernier échoue sous
     * `php artisan test` (aucun serveur n'écoute pendant la suite) et reste fragile même en
     * prod (aller-retour réseau vers soi-même, dépendant de la résolution DNS/du routage
     * public). `app()->handle()` traverse le kernel HTTP normalement (routing, middleware)
     * sans passer par un vrai socket.
     */
    private function requestOauthToken(array $params): ?array
    {
        // Office fermé, l'administrateur n'entre que grâce à son cookie de maintenance : la requête interne traverse le même
        // contrôle et le perdait (page 503, donc « jeton impossible » à la connexion et session non renouvelée). On lui
        // rend SON cookie, tel quel : s'il est faux ou absent, le contrôle le refuse comme pour n'importe quelle requête.
        // À lire AVANT `handle()`, qui remplace la requête courante par la requête interne.
        $bypass = request()->cookies->get('laravel_maintenance');
        $cookies = is_string($bypass) && $bypass !== '' ? ['laravel_maintenance' => $bypass] : [];

        $response = app()->handle(Request::create('/oauth/token', 'POST', $params, $cookies));

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        return json_decode($response->getContent(), true);
    }

    /**
     * Passport n'a pas de notion de durée de refresh token conditionnelle à l'émission
     * (Passport::refreshTokensExpireIn() est un réglage global) — on raccourcit donc après
     * coup l'expiration du refresh token tout juste émis quand "remember_me" n'est pas
     * coché. L'access token est un JWT dont le claim `jti` correspond à l'id de la ligne
     * oauth_access_tokens ; le refresh token associé s'y retrouve par access_token_id.
     */
    private function shortenRefreshTokenExpiration(string $accessToken): void
    {
        $accessTokenId = $this->accessTokenId($accessToken);

        if ($accessTokenId) {
            RefreshToken::where('access_token_id', $accessTokenId)
                ->update(['expires_at' => now()->addHours(12)]);
        }
    }

    /** L'access token est un JWT dont le claim `jti` est l'id de la ligne oauth_access_tokens. */
    private function accessTokenId(string $accessToken): ?string
    {
        $payload = json_decode(base64_decode(strtr(explode('.', $accessToken)[1] ?? '', '-_', '+/')), true);

        return $payload['jti'] ?? null;
    }

    private function userPayload(User $user): array
    {
        return [
            'id'         => $user->id,
            'email'      => $user->email,
            'is_admin'   => $user->hasRole('admin'),
            'characters' => $user->characters->load('city.province.kingdom')->map(fn ($character) => [
                'id'            => $character->id,
                'pseudo'        => $character->pseudo,
                'city_id'       => $character->city_id,
                'city_name'     => $character->city?->city_name,
                'province_name' => $character->city?->province?->province_name,
                'kingdom_name'  => $character->city?->province?->kingdom?->kingdom_name,
                'is_validated'  => $character->is_validated,
                'pending_residence_change' => $character->pending_residence_change,
            ]),
        ];
    }
}

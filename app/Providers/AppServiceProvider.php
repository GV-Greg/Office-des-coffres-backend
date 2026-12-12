<?php

namespace App\Providers;

use App\Http\Controllers\Api\Anim\RewardsAnonymousController;
use App\Models\AnimRewardsGrid;
use App\Services\AnimAccess;
use App\Support\ModuleDataEncrypter;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Console\KeyGenerateCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Chiffreur dédié aux données de module, alimenté par MODULE_DATA_KEY et jamais par
        // APP_KEY. Résolu paresseusement : une
        // installation sans MODULE_DATA_KEY doit continuer de fonctionner tant qu'aucun module
        // chiffré n'est utilisé — aucune table de module n'existe encore.
        $this->app->singleton(ModuleDataEncrypter::class, static function ($app): ModuleDataEncrypter {
            return ModuleDataEncrypter::fromConfig($app->make('config')->get('module_data'));
        });

        // AnimAccess cible par défaut AnimDecodeActivity. RewardsAnonymousController doit l'avoir
        // lié à AnimRewardsGrid via un binding contextuel.
        $this->app->when(RewardsAnonymousController::class)
            ->needs(AnimAccess::class)
            ->give(fn () => new AnimAccess(AnimRewardsGrid::class));
    }

    public function boot(): void
    {
        // Plancher de tout /api/* (branché par throttleApi() dans bootstrap/app.php). Déclaré
        // ici depuis l'origine sans jamais être appliqué jusqu'au 29/09/2026 : login se laissait
        // essayer sans borne. `user('api')` : le throttle passe avant auth:api, et la garde par
        // défaut (web, session) ne voit pas le jeton Passport.
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user('api')?->id ?: $request->ip());
        });

        // Deux couches : (email, IP) serré contre l'essai de mots de passe sur un compte, IP
        // seule plus large contre le balayage d'un mot de passe sur beaucoup de comptes — une IP
        // de jeu est souvent partagée, d'où la marge. L'email soumis compte qu'il existe ou non :
        // un compteur réservé aux comptes existants ferait du 429 un oracle d'inscription. Pas
        // de verrouillage de compte : un tiers pourrait bloquer n'importe quel joueur.
        RateLimiter::for('login', function (Request $request) {
            $email = $this->limiterEmail($request);

            return [
                Limit::perMinute(5)->by('login:'.$email.'|'.$request->ip()),
                Limit::perMinute(30)->by('login-ip:'.$request->ip()),
            ];
        });

        // Comptes créés en rafale et emails de vérification sortants.
        RateLimiter::for('register', function (Request $request) {
            return Limit::perMinute(5)->by('register:'.$request->ip());
        });

        // « Mot de passe oublié » (24/11/2026) : la demande envoie un email — serrée par adresse, plus large par IP ; l'adresse soumise compte qu'elle ait un
        // compte ou non (un compteur réservé aux comptes ferait du 429 un oracle). La confirmation devine un jeton : serrée par IP.
        RateLimiter::for('password-reset', function (Request $request) {
            $email = $this->limiterEmail($request);

            return [
                Limit::perMinute(3)->by('password-reset:'.$email.'|'.$request->ip()),
                Limit::perHour(10)->by('password-reset-ip:'.$request->ip()),
            ];
        });
        RateLimiter::for('password-reset-confirm', function (Request $request) {
            return Limit::perMinute(10)->by('password-reset-confirm:'.$request->ip());
        });

        // Laissez-passer de maintenance : le secret se devine par essais, donc serré par IP (rafale par minute, puis total par heure).
        RateLimiter::for('maintenance-bypass', function (Request $request) {
            return [
                Limit::perMinute(5)->by('maintenance-bypass:'.$request->ip()),
                Limit::perHour(30)->by('maintenance-bypass-hour:'.$request->ip()),
            ];
        });

        // Exige déjà un refresh token valide : limite généreuse, un onglet rafraîchit toutes
        // les heures.
        RateLimiter::for('refresh', function (Request $request) {
            return Limit::perMinute(20)->by('refresh:'.$request->ip());
        });

        // Décode le code, mode SANS COMPTE (aucun jeton à compter : tout se compte par adresse et par slug).
        // Création : une activité ouverte par connexion est déjà la règle (D17) ; ceci borne seulement les rafales.
        RateLimiter::for('anim-create', function (Request $request) {
            return Limit::perMinute(3)->by('anim-create:'.$request->ip());
        });

        // Preuve d'auteur (slug public + mot de passe) : serré par slug ET par IP, comme `login` — le slug étant public,
        // n'importe qui peut essayer des mots de passe sur l'activité d'un autre. Compté que le slug existe ou non.
        RateLimiter::for('anim-access', function (Request $request) {
            $slug = mb_strtolower((string) $request->route('slug'));

            return [
                Limit::perMinute(5)->by('anim-access:'.$slug.'|'.$request->ip()),
                Limit::perMinute(30)->by('anim-access-ip:'.$request->ip()),
            ];
        });

        // Demande d'un lien de réinitialisation : borne l'envoi d'emails à l'adresse d'un tiers (D35).
        RateLimiter::for('anim-reset', function (Request $request) {
            $slug = mb_strtolower((string) $request->route('slug'));

            return [
                Limit::perMinute(3)->by('anim-reset:'.$slug.'|'.$request->ip()),
                Limit::perMinute(10)->by('anim-reset-ip:'.$request->ip()),
            ];
        });

        // Aperçu et disponibilité du slug : appelé à la frappe, donc plus large.
        RateLimiter::for('anim-slug', function (Request $request) {
            return Limit::perMinute(60)->by('anim-slug:'.$request->ip());
        });

        Event::listen(
            Registered::class,
            SendEmailVerificationNotification::class,
        );

        // Migration Sanctum → Passport (#13) : access token
        // court (1 h, voir docs/DECISIONS.md) dans tous les cas, refresh token long par défaut (30 j) — AuthController
        // raccourcit explicitement l'expiration du refresh token à 12h après coup si
        // "remember_me" n'est pas coché, Passport n'ayant pas de notion de durée conditionnelle
        // à l'émission.
        $this->protectKeyGenerateInProduction();

        // migrate:fresh, refresh, reset, rollback et db:wipe : refusées en production, --force compris.
        DB::prohibitDestructiveCommands($this->app->isProduction());

        Passport::enablePasswordGrant();
        Passport::tokensExpireIn(now()->addHour());
        Passport::refreshTokensExpireIn(now()->addDays(30));
    }

    /**
     * Adresse soumise, telle qu'un limiteur la compte. Le limiteur passe AVANT la validation : une adresse envoyée en
     * tableau y arrive telle quelle, et la convertir en chaîne répondait 500. Elle compte ici comme vide ; la
     * validation la refuse ensuite (422).
     */
    private function limiterEmail(Request $request): string
    {
        $email = $request->input('email');

        return is_string($email) ? mb_strtolower(trim($email)) : '';
    }

    /**
     * Ceinture-bretelles de la clé dédiée (Données utilisateur #11).
     *
     * `key:generate` ne touche qu'`APP_KEY`, dont la rotation ne coûte qu'une reconnexion — les
     * données de module, elles, dépendent de MODULE_DATA_KEY et ne sont pas concernées. Reste
     * qu'en production la commande invalide sessions, cookies et jetons de réinitialisation de
     * tout le monde : elle n'a aucune raison d'être lancée là, et une faute de frappe dans un
     * shell de prod ne doit pas suffire.
     *
     * Laravel protège déjà via `ConfirmableTrait`, mais `--force` passe outre — ici, non. Ce
     * blocage se contourne (un accès direct au `.env`), c'est pourquoi il ne remplace pas la
     * vraie défense : la clé dédiée elle-même.
     */
    private function protectKeyGenerateInProduction(): void
    {
        // Corrections du contrôleur, lot 4 : Laravel 13 n'enregistre plus la commande sous l'alias `command.key.generate`
        // (l'ancien `extend` de cet alias ne s'exécutait donc plus), il résout la CLASSE. On lie donc la classe, et
        // l'environnement se lit À L'EXÉCUTION : la commande reste celle de Laravel partout ailleurs qu'en production.
        // `extend` et non `bind` : le fournisseur d'Artisan est différé et enregistre ses commandes au premier besoin, ce qui
        // écraserait un `bind` posé ici ; une extension s'applique après toute résolution.
        $this->app->extend(KeyGenerateCommand::class, function () {
            return new class extends KeyGenerateCommand
            {
                public function handle(): int
                {
                    if (! $this->laravel->environment('production')) {
                        // `handle()` de Laravel ne rend rien (void) : hors production, on garde son comportement et son code de sortie (0).
                        parent::handle();

                        return self::SUCCESS;
                    }

                    $this->components->error(
                        'key:generate est désactivée en production sur ce projet. Faire tourner '
                        .'APP_KEY déconnecte tout le monde, et un --force sur MODULE_DATA_KEY '
                        .'rendrait les données de module illisibles. '
                        .'Voir backend/docs/ARCHITECTURE.md, « Chiffrement des données de module ».'
                    );

                    return self::FAILURE;
                }
            };
        });
    }
}

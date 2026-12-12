<?php

use App\Models\User;
use App\Notifications\PasswordResetLink;
use Database\Seeders\PassportClientSeeder;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;

/*
  Ce qu'un changement d'identifiants doit fermer (11/12/2026) : sessions, changement d'adresse en attente, lien de
  réinitialisation en attente. Les appareils se connectent POUR DE VRAI : le défaut venait du jeton de rafraîchissement
  qui survit à la révocation de son jeton d'accès (une seconde connexion le fait), qu'un jeton simulé n'a pas.
*/

beforeEach(function () {
    $this->seed(PassportClientSeeder::class);
    Notification::fake();
});

const CHANGED_PASSWORD = 'azerty-azerty';

function connectDevice(User $user): array
{
    return test()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'remember_me' => true])
        ->assertOk()->json();
}

function refreshStatus(array $device): int
{
    Auth::forgetGuards();

    return test()->postJson('/api/v1/auth/refresh', ['refresh_token' => $device['refresh_token'], 'remember_me' => true])->status();
}

/** Le lien signé de confirmation d'adresse, tel qu'il part par email. */
function emailChangeLink(User $user, string $newEmail): string
{
    $url = URL::temporarySignedRoute('account.email.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($newEmail)]);

    return parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
}

function resetThroughApi(User $user): void
{
    test()->postJson('/api/v1/auth/reset-password', [
        'token' => Password::broker()->createToken($user), 'email' => $user->email,
        'password' => CHANGED_PASSWORD, 'password_confirmation' => CHANGED_PASSWORD,
    ])->assertOk();
}

function changePasswordFromProfile(array $device): void
{
    Auth::forgetGuards();

    test()->patchJson('/api/v1/auth/account/password', [
        'current_password' => 'password', 'password' => CHANGED_PASSWORD, 'password_confirmation' => CHANGED_PASSWORD,
    ], ['Authorization' => 'Bearer '.$device['access_token']])->assertOk();
}

function hasResetLink(User $user): bool
{
    return DB::table('password_reset_tokens')->where('email', $user->email)->exists();
}

// ─── Les sessions ─────────────────────────────────────────────────────────

test('témoin : sans changement, le premier appareil se reconnecte encore après la connexion d\'un second', function () {
    $user = User::factory()->create();
    $first = connectDevice($user);
    connectDevice($user);

    expect(refreshStatus($first))->toBe(200);
});

test('une réinitialisation coupe TOUS les appareils, y compris celui dont le jeton d\'accès était déjà révoqué', function () {
    $user = User::factory()->create();
    $first = connectDevice($user);
    $second = connectDevice($user);

    resetThroughApi($user);

    expect(refreshStatus($first))->toBe(401)->and(refreshStatus($second))->toBe(401);
});

test('un changement depuis le profil garde l\'appareil courant et coupe les autres, orphelins compris', function () {
    $user = User::factory()->create();
    $first = connectDevice($user);
    $current = connectDevice($user);

    changePasswordFromProfile($current);

    expect(refreshStatus($first))->toBe(401)->and(refreshStatus($current))->toBe(200);
});

test('la confirmation d\'une nouvelle adresse coupe TOUS les appareils, orphelins compris', function () {
    $user = User::factory()->create(['pending_email' => 'nouvelle@test.com']);
    $first = connectDevice($user);
    $second = connectDevice($user);
    Auth::forgetGuards();

    $this->getJson(emailChangeLink($user, 'nouvelle@test.com'))->assertOk();

    expect(refreshStatus($first))->toBe(401)->and(refreshStatus($second))->toBe(401);
});

// ─── Ce qui était en attente ──────────────────────────────────────────────

test('une réinitialisation annule le changement d\'adresse en attente : le lien envoyé avant est refusé', function () {
    $user = User::factory()->create(['email' => 'joueur@test.com', 'pending_email' => 'intrus@test.com']);
    $link = emailChangeLink($user, 'intrus@test.com');

    resetThroughApi($user);

    $this->getJson($link)->assertStatus(403);
    expect($user->refresh()->email)->toBe('joueur@test.com')->and($user->pending_email)->toBeNull();
});

test('un changement depuis le profil annule le changement d\'adresse en attente et le lien de réinitialisation', function () {
    $user = User::factory()->create(['email' => 'joueur@test.com', 'pending_email' => 'intrus@test.com']);
    $link = emailChangeLink($user, 'intrus@test.com');
    $device = connectDevice($user);
    Password::broker()->createToken($user);
    expect(hasResetLink($user))->toBeTrue();

    changePasswordFromProfile($device);

    expect(hasResetLink($user))->toBeFalse();
    $this->getJson($link)->assertStatus(403);
    expect($user->refresh()->email)->toBe('joueur@test.com')->and($user->pending_email)->toBeNull();
});

// ─── Les écrans du panneau qui écrivent un mot de passe ───────────────────

test('panneau, profil : le mot de passe changé coupe les sessions et annule ce qui était en attente', function () {
    $user = User::factory()->create(['pending_email' => 'intrus@test.com']);
    $first = connectDevice($user);
    $second = connectDevice($user);
    Password::broker()->createToken($user);
    Auth::forgetGuards();

    $this->actingAs($user, 'web')->put('/password', [
        'current_password' => 'password', 'password' => CHANGED_PASSWORD, 'password_confirmation' => CHANGED_PASSWORD,
    ])->assertSessionHasNoErrors();

    expect($user->refresh()->pending_email)->toBeNull()
        ->and(hasResetLink($user))->toBeFalse()
        ->and($user->tokens()->where('revoked', false)->count())->toBe(0)
        ->and(refreshStatus($first))->toBe(401)
        ->and(refreshStatus($second))->toBe(401);
});

test('panneau, réinitialisation par lien : mêmes effets', function () {
    $user = User::factory()->create(['pending_email' => 'intrus@test.com']);
    $first = connectDevice($user);
    $second = connectDevice($user);
    $token = Password::broker()->createToken($user);
    Auth::forgetGuards();

    $this->post('/reset-password', [
        'token' => $token, 'email' => $user->email, 'password' => CHANGED_PASSWORD, 'password_confirmation' => CHANGED_PASSWORD,
    ])->assertSessionHasNoErrors();

    expect($user->refresh()->pending_email)->toBeNull()
        ->and(hasResetLink($user))->toBeFalse()
        ->and($user->tokens()->where('revoked', false)->count())->toBe(0)
        ->and(refreshStatus($first))->toBe(401)
        ->and(refreshStatus($second))->toBe(401);
});

// ─── « Se souvenir de moi » du panneau ────────────────────────────────────

/** Connexion au panneau avec la case cochée : rend le nom et la valeur du cookie que garde le navigateur. */
function rememberOnPanel(User $user): array
{
    $name = Auth::guard('web')->getRecallerName();
    $cookie = test()->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => 'on'])
        ->assertSessionHasNoErrors()->getCookie($name);
    forgetPanelSession();

    return [$name, $cookie->getValue()];
}

/**
 * La session expire (ou le navigateur est fermé) : il ne reste que les cookies. 🔴 Une requête avec jeton laisse la garde
 * `api` par défaut dans le test ; sans retour à `web`, le panneau ignorerait le cookie et refuserait toujours.
 */
function forgetPanelSession(): void
{
    test()->flushSession();
    test()->withCookie(config('session.cookie'), '');
    Auth::forgetGuards();
    Auth::shouldUse('web');
}

test('témoin : sans changement, le cookie seul rouvre le panneau', function () {
    $user = User::factory()->create();
    [$name, $recaller] = rememberOnPanel($user);

    // Contrôle négatif : sans cookie, la session oubliée ne laisse entrer personne.
    $this->get('/profile')->assertRedirect('/login');
    forgetPanelSession();

    $this->withCookie($name, $recaller)->get('/profile')->assertOk();
});

test('témoin : après une requête avec jeton qui ne change rien, le cookie seul rouvre encore le panneau', function () {
    $user = User::factory()->create();
    [$name, $recaller] = rememberOnPanel($user);
    $device = connectDevice($user);
    Auth::forgetGuards();
    $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$device['access_token']])->assertOk();
    forgetPanelSession();

    $this->withCookie($name, $recaller)->get('/profile')->assertOk();
});

test('un mot de passe changé, par toute voie, périme le cookie « se souvenir de moi »', function (Closure $change) {
    $user = User::factory()->create();
    [$name, $recaller] = rememberOnPanel($user);

    $change($user);
    forgetPanelSession();
    // Sans ce contrôle, un changement qui n'a pas lieu ferait accuser le cookie à tort.
    expect(Hash::check(CHANGED_PASSWORD, $user->refresh()->password))->toBeTrue();

    $this->withCookie($name, $recaller)->get('/profile')->assertRedirect('/login');
})->with([
    'profil du site des joueurs' => [function (User $user): void {
        changePasswordFromProfile(connectDevice($user));
    }],
    'réinitialisation du site des joueurs' => [function (User $user): void {
        resetThroughApi($user);
    }],
    'profil du panneau' => [function (User $user): void {
        test()->actingAs($user, 'web')->put('/password', [
            'current_password' => 'password', 'password' => CHANGED_PASSWORD, 'password_confirmation' => CHANGED_PASSWORD,
        ])->assertSessionHasNoErrors();
    }],
    'réinitialisation du panneau' => [function (User $user): void {
        test()->post('/reset-password', [
            'token' => Password::broker()->createToken($user), 'email' => $user->email,
            'password' => CHANGED_PASSWORD, 'password_confirmation' => CHANGED_PASSWORD,
        ])->assertSessionHasNoErrors();
    }],
]);

// ─── Les sessions du panneau ouvertes en même temps ───────────────────────

/** Ouvre une session du panneau dans « un navigateur » et rend l'identifiant que garde son cookie. */
function openPanelSession(User $user, bool $followsRedirect = true): string
{
    forgetPanelSession();
    $name = config('session.cookie');
    $id = test()->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasNoErrors()->getCookie($name)->getValue();
    if ($followsRedirect) {
        test()->withCookie($name, $id)->get('/profile')->assertOk();
    }
    forgetPanelSession();

    return $id;
}

/** La page protégée, demandée avec cette session-là et elle seule. */
function profileWithSession(string $id)
{
    forgetPanelSession();

    return test()->withCookie(config('session.cookie'), $id)->get('/profile');
}

test('témoin : deux sessions du panneau tiennent ensemble, un identifiant inconnu est refusé', function () {
    $user = User::factory()->create();
    $first = openPanelSession($user);
    $second = openPanelSession($user);

    profileWithSession($first)->assertOk();
    profileWithSession($second)->assertOk();
    profileWithSession(str_repeat('a', 40))->assertRedirect('/login');
});

test('une session qui n\'a rien demandé depuis sa connexion est fermée elle aussi', function () {
    $user = User::factory()->create();
    $silent = openPanelSession($user, followsRedirect: false);

    resetThroughApi($user);

    profileWithSession($silent)->assertRedirect('/login');
});

test('un mot de passe changé ferme les autres sessions du panneau', function (Closure $change, bool $changerStays) {
    $user = User::factory()->create();
    $changer = openPanelSession($user);
    $other = openPanelSession($user);

    $change($user, $changer);
    forgetPanelSession();
    expect(Hash::check(CHANGED_PASSWORD, $user->refresh()->password))->toBeTrue();

    profileWithSession($other)->assertRedirect('/login');
    $response = profileWithSession($changer);
    $changerStays ? $response->assertOk() : $response->assertRedirect('/login');
})->with([
    'profil du site des joueurs' => [function (User $user): void {
        changePasswordFromProfile(connectDevice($user));
    }, false],
    'réinitialisation du site des joueurs' => [function (User $user): void {
        resetThroughApi($user);
    }, false],
    'profil du panneau' => [function (User $user, string $session): void {
        test()->withCookie(config('session.cookie'), $session)->put('/password', [
            'current_password' => 'password', 'password' => CHANGED_PASSWORD, 'password_confirmation' => CHANGED_PASSWORD,
        ])->assertSessionHasNoErrors();
    }, true],
    'réinitialisation du panneau' => [function (User $user): void {
        test()->post('/reset-password', [
            'token' => Password::broker()->createToken($user), 'email' => $user->email,
            'password' => CHANGED_PASSWORD, 'password_confirmation' => CHANGED_PASSWORD,
        ])->assertSessionHasNoErrors()->assertRedirect(route('login'));
    }, false],
]);

// ─── La demande de lien et l'adresse envoyée en tableau ───────────────────

test('une adresse envoyée en tableau est refusée en 422, jamais en 500', function (string $route) {
    $this->postJson($route, ['email' => ['joueur@test.com'], 'password' => 'password'])
        ->assertStatus(422)->assertJsonValidationErrors(['email']);
})->with([
    'connexion' => '/api/v1/auth/login',
    'demande de lien' => '/api/v1/auth/forgot-password',
]);

test('la demande de lien répond AVANT de créer le jeton et d\'envoyer : sa durée ne dit pas si le compte existe', function () {
    $user = User::factory()->create(['email' => 'joueur@test.com']);
    $atResponse = null;
    Event::listen(RequestHandled::class, function () use ($user, &$atResponse): void {
        $atResponse = ['lien' => hasResetLink($user), 'envois' => Notification::sent($user, PasswordResetLink::class)->count()];
    });

    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'joueur@test.com'])->assertOk();

    expect($atResponse)->toBe(['lien' => false, 'envois' => 0])
        ->and(hasResetLink($user))->toBeTrue();
    Notification::assertSentTo($user, PasswordResetLink::class);
});

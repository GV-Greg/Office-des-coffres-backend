<?php

use App\Models\User;
use App\Notifications\PasswordResetLink;
use Database\Seeders\PassportClientSeeder;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

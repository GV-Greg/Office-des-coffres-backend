<?php

// Laissez-passer de maintenance par cookie (lot B des alertes CodeQL du frontend, 06/12/2026).
//
// Le site des joueurs échange le secret tapé par l'administrateur contre le cookie natif de Laravel, au lieu de garder le secret
// (stockage du navigateur) et de le renvoyer en en-tête à chaque appel.

use App\Models\User;
use Database\Seeders\PassportClientSeeder;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Log;

const BYPASS_TEST_SECRET = 'secret-du-cookie-0123456789';

function closeTheOfficeWithSecret(?string $secret = BYPASS_TEST_SECRET): void
{
    app()->maintenanceMode()->activate([
        'except' => [],
        'redirect' => null,
        'retry' => 300,
        'refresh' => null,
        'secret' => $secret,
        'status' => 503,
        'template' => null,
    ]);
}

afterEach(function () {
    if (app()->maintenanceMode()->active()) {
        app()->maintenanceMode()->deactivate();
    }
});

test('fermé, le bon secret donne le cookie natif : HttpOnly, 12 h, valide pour la signature', function () {
    closeTheOfficeWithSecret();

    $response = $this->postJson('/api/v1/maintenance/bypass', ['secret' => BYPASS_TEST_SECRET]);

    $response->assertOk()->assertExactJson(['success' => true]);
    $cookie = $response->getCookie('laravel_maintenance', false);
    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getExpiresTime())->toBeGreaterThan(time() + 11 * 3600)
        ->and($cookie->getExpiresTime())->toBeLessThanOrEqual(time() + 12 * 3600 + 5)
        ->and(MaintenanceModeBypassCookie::isValid($cookie->getValue(), BYPASS_TEST_SECRET))->toBeTrue();
});

test('le cookie ne contient JAMAIS le secret : une échéance et sa signature', function () {
    closeTheOfficeWithSecret();

    $value = $this->postJson('/api/v1/maintenance/bypass', ['secret' => BYPASS_TEST_SECRET])
        ->getCookie('laravel_maintenance', false)->getValue();

    expect($value)->not->toContain(BYPASS_TEST_SECRET)
        ->and(base64_decode($value))->not->toContain(BYPASS_TEST_SECRET)
        ->and(array_keys(json_decode(base64_decode($value), true)))->toEqual(['expires_at', 'mac']);
});

test('le cookie obtenu ouvre l\'API fermée, sans aucun en-tête de secret', function () {
    closeTheOfficeWithSecret();
    $this->getJson('/api/v1/map')->assertStatus(503);

    $value = $this->postJson('/api/v1/maintenance/bypass', ['secret' => BYPASS_TEST_SECRET])
        ->getCookie('laravel_maintenance', false)->getValue();

    // `withCredentials` : comme le site des joueurs, dont les appels portent les cookies (sans lui, un test JSON n'envoie aucun cookie).
    $this->withCredentials()->withUnencryptedCookie('laravel_maintenance', $value)->getJson('/api/v1/map')->assertOk();
});

test('un cookie signé avec un autre secret n\'ouvre rien', function () {
    closeTheOfficeWithSecret();
    $forged = MaintenanceModeBypassCookie::create('un-autre-secret')->getValue();

    $this->withCredentials()->withUnencryptedCookie('laravel_maintenance', $forged)->getJson('/api/v1/map')->assertStatus(503);
});

test('le cookie est marqué Secure quand le serveur le demande (réglage de session)', function () {
    config(['session.secure' => true]);
    closeTheOfficeWithSecret();

    $cookie = $this->postJson('/api/v1/maintenance/bypass', ['secret' => BYPASS_TEST_SECRET])->getCookie('laravel_maintenance', false);

    expect($cookie->isSecure())->toBeTrue();
});

test('UNE SEULE réponse de refus : secret faux, absent, mal formé, ou Office ouvert', function () {
    // Le limiteur a son propre test ; ici on compte les réponses, pas les tentatives.
    $this->withoutMiddleware(ThrottleRequests::class);
    $refus = ['success' => false, 'message' => 'bypass_refused'];

    // Office ouvert : la route ne dit pas s'il est fermé.
    $this->postJson('/api/v1/maintenance/bypass', ['secret' => BYPASS_TEST_SECRET])->assertStatus(422)->assertExactJson($refus);
    $this->postJson('/api/v1/maintenance/bypass', [])->assertStatus(422)->assertExactJson($refus);

    closeTheOfficeWithSecret();
    foreach ([['secret' => 'faux'], ['secret' => ''], [], ['secret' => ['a']], ['secret' => 12345], ['secret' => BYPASS_TEST_SECRET.'x'], ['secret' => substr(BYPASS_TEST_SECRET, 0, -1)]] as $body) {
        $response = $this->postJson('/api/v1/maintenance/bypass', $body);
        $response->assertStatus(422)->assertExactJson($refus);
        expect($response->getCookie('laravel_maintenance', false))->toBeNull();
    }
});

test('fermé sans secret (artisan down sans --secret) : jamais de cookie, quoi qu\'on envoie', function () {
    closeTheOfficeWithSecret(null);

    $this->postJson('/api/v1/maintenance/bypass', ['secret' => ''])->assertStatus(422);
    $this->postJson('/api/v1/maintenance/bypass', [])->assertStatus(422);
});

test('le secret se devine par essais : la sixième tentative de la minute est refusée (429)', function () {
    closeTheOfficeWithSecret();

    foreach (range(1, 5) as $i) {
        $this->postJson('/api/v1/maintenance/bypass', ['secret' => 'faux-'.$i])->assertStatus(422);
    }
    $this->postJson('/api/v1/maintenance/bypass', ['secret' => BYPASS_TEST_SECRET])->assertStatus(429);
});

test('le site des joueurs peut l\'appeler avec ses identifiants : préflight accepté, origine répétée, identifiants autorisés', function () {
    config(['cors.allowed_origins' => ['https://officedescoffres.creacube.be']]);
    closeTheOfficeWithSecret();

    $this->call('OPTIONS', '/api/v1/maintenance/bypass', server: [
        'HTTP_ORIGIN' => 'https://officedescoffres.creacube.be',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
    ])->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'https://officedescoffres.creacube.be')
        ->assertHeader('Access-Control-Allow-Credentials', 'true');

    $this->postJson('/api/v1/maintenance/bypass', ['secret' => BYPASS_TEST_SECRET], ['Origin' => 'https://officedescoffres.creacube.be'])
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', 'https://officedescoffres.creacube.be')
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
});

test('le secret n\'est jamais écrit dans les journaux, qu\'il soit bon ou faux', function () {
    $logs = [];
    Log::listen(function ($message) use (&$logs) {
        $logs[] = $message->message.json_encode($message->context);
    });
    closeTheOfficeWithSecret();

    $this->postJson('/api/v1/maintenance/bypass', ['secret' => BYPASS_TEST_SECRET]);
    $this->postJson('/api/v1/maintenance/bypass', ['secret' => 'essai-secret-faux']);

    expect(implode(' ', $logs))->not->toContain(BYPASS_TEST_SECRET)->not->toContain('essai-secret-faux');
});

// --- Connexion pendant la maintenance (06/12/2026) ---
// `login()` et `refresh()` demandent leurs jetons à /oauth/token par une requête INTERNE (`app()->handle()`), qui traverse
// le même contrôle de maintenance : sans le cookie de l'administrateur, elle recevait la page 503 et la connexion répondait
// « Émission du jeton d'accès impossible. » (500), Office fermé, laissez-passer en main.

function adminWithBypassCookie(): array
{
    test()->seed(PassportClientSeeder::class);
    $user = User::factory()->create(['password' => bcrypt('password123')]);
    $openLogin = test()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password123'])->assertOk();

    closeTheOfficeWithSecret();
    $value = test()->postJson('/api/v1/maintenance/bypass', ['secret' => BYPASS_TEST_SECRET])
        ->getCookie('laravel_maintenance', false)->getValue();

    return [$user, $openLogin->json('refresh_token'), $value];
}

test('Office fermé, l\'administrateur au cookie se connecte et reçoit ses jetons', function () {
    [$user, , $cookie] = adminWithBypassCookie();

    $response = $this->withCredentials()->withUnencryptedCookie('laravel_maintenance', $cookie)
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password123']);

    $response->assertOk()->assertJsonStructure(['success', 'access_token', 'refresh_token', 'expires_in']);
});

test('Office fermé, l\'administrateur au cookie renouvelle sa session', function () {
    [, $refreshToken, $cookie] = adminWithBypassCookie();

    $this->withCredentials()->withUnencryptedCookie('laravel_maintenance', $cookie)
        ->postJson('/api/v1/auth/refresh', ['refresh_token' => $refreshToken])
        ->assertOk()->assertJsonStructure(['success', 'access_token', 'refresh_token', 'expires_in']);
});

test('Office fermé, sans cookie valide la connexion reste refusée (503), même avec le bon mot de passe', function () {
    [$user] = adminWithBypassCookie();
    $forged = MaintenanceModeBypassCookie::create('un-autre-secret')->getValue();

    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password123'])->assertStatus(503);
    $this->withCredentials()->withUnencryptedCookie('laravel_maintenance', $forged)
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password123'])->assertStatus(503);
});

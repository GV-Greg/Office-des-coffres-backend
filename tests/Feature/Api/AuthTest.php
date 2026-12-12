<?php

use App\Models\City;
use App\Models\User;
use App\Notifications\VerifyApiEmail;
use Database\Seeders\PassportClientSeeder;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Laravel\Passport\RefreshToken;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

// Le client OAuth "password grant" (utilisé par login()/refresh() en interne) n'existe qu'en
// base — RefreshDatabase ne seed rien automatiquement (voir Pest.php), donc chaque test qui
// passe par le vrai flux OAuth doit le recréer explicitement.
beforeEach(fn () => $this->seed(PassportClientSeeder::class));

// --- Register ---

test('un utilisateur peut créer un compte', function () {
    Notification::fake();

    $response = $this->postJson('/api/v1/auth/register', [
        'email' => 'artifice@test.com',
        'password' => 'password123',
        'confirmation' => 'password123',
    ]);

    $response->assertStatus(201)->assertJsonPath('success', true);

    $user = User::where('email', 'artifice@test.com')->first();
    expect($user)->not->toBeNull();
    expect($user->hasVerifiedEmail())->toBeFalse();

    Notification::assertSentTo($user, VerifyApiEmail::class);
});

test('l\'inscription échoue si l\'email est déjà utilisé', function () {
    User::factory()->create(['email' => 'pris@test.com']);

    $this->postJson('/api/v1/auth/register', [
        'email' => 'pris@test.com',
        'password' => 'password123',
        'confirmation' => 'password123',
    ])->assertStatus(422)->assertJsonPath('errors.email.0', fn ($msg) => str_contains($msg, 'déjà'));
});

test('l\'inscription échoue si la confirmation ne correspond pas', function () {
    $this->postJson('/api/v1/auth/register', [
        'email' => 'test@test.com',
        'password' => 'password123',
        'confirmation' => 'different',
    ])->assertStatus(422)->assertJsonValidationErrors(['confirmation']);
});

test('l\'inscription échoue si le mot de passe est trop court', function () {
    $this->postJson('/api/v1/auth/register', [
        'email' => 'test@test.com',
        'password' => 'court',
        'confirmation' => 'court',
    ])->assertStatus(422)->assertJsonValidationErrors(['password']);
});

// --- Verify email ---

function signedVerifyUrl(User $user): string
{
    return URL::temporarySignedRoute('verification.verify.api', now()->addMinutes(60), [
        'id' => $user->id,
        'hash' => sha1($user->getEmailForVerification()),
    ]);
}

test('le lien de vérification confirme l\'email et connecte automatiquement', function () {
    $user = User::factory()->unverified()->create();

    $response = $this->get(signedVerifyUrl($user));

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toStartWith(config('app.frontend_url').'/verify-email?token=');
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

// --- Verify email depuis le site des joueurs (05/10/2026) ---
// L'email pointe vers /verify-email du site ; la page rappelle l'API en JSON avec les mêmes
// paramètres. La redirection ci-dessus reste pour les liens envoyés avant.

function frontendVerifyLink(User $user): array
{
    $url = (new VerifyApiEmail)->toMail($user)->actionUrl;
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

    return [$url, $q];
}

test('l\'email de confirmation pointe vers le site des joueurs, jamais vers l\'API', function () {
    [$url, $q] = frontendVerifyLink(User::factory()->unverified()->create());

    expect($url)->toStartWith(rtrim(config('app.frontend_url'), '/').'/verify-email?')
        ->and(array_keys($q))->toBe(['id', 'hash', 'expires', 'signature'])
        ->and($url)->not->toContain('/api/');
});

test('la page du site confirme l\'email en rappelant l\'API en JSON avec les paramètres du lien', function () {
    $user = User::factory()->unverified()->create();
    [, $q] = frontendVerifyLink($user);

    $this->getJson("/api/v1/auth/verify-email/{$q['id']}/{$q['hash']}?expires={$q['expires']}&signature={$q['signature']}")
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure(['access_token']);

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

test('en JSON, une signature altérée ou un hash faux sont refusés (403)', function () {
    $user = User::factory()->unverified()->create();
    [, $q] = frontendVerifyLink($user);

    $this->getJson("/api/v1/auth/verify-email/{$q['id']}/{$q['hash']}?expires={$q['expires']}&signature=faux")
        ->assertStatus(403);

    $bad = URL::temporarySignedRoute('verification.verify.api', now()->addHour(), ['id' => $user->id, 'hash' => 'faux']);
    $this->getJson($bad)->assertStatus(403)->assertJsonPath('success', false);

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

test('un lien de vérification avec un hash incorrect redirige avec une erreur', function () {
    $user = User::factory()->unverified()->create();

    // Signature Laravel valide, mais hash ne correspondant pas à l'email du user
    // (simule un lien altéré/pour un autre compte) : doit être rejeté par le contrôleur,
    // pas seulement par le middleware `signed`.
    $url = URL::temporarySignedRoute('verification.verify.api', now()->addMinutes(60), [
        'id' => $user->id,
        'hash' => sha1('autre-email@test.com'),
    ]);

    $response = $this->get($url);

    $response->assertRedirect(config('app.frontend_url').'/verify-email?error=invalid');
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

test('un lien de vérification altéré (signature invalide) est rejeté', function () {
    $user = User::factory()->unverified()->create();

    $this->get('/api/v1/auth/verify-email/'.$user->id.'/wronghash?expires=9999999999&signature=invalid')
        ->assertForbidden();

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

test('on peut redemander un email de vérification', function () {
    Notification::fake();
    $user = User::factory()->unverified()->create();

    $this->postJson('/api/v1/auth/resend-verification', ['email' => $user->email])
        ->assertOk()->assertJsonPath('success', true);

    Notification::assertSentTo($user, VerifyApiEmail::class);
});

test('redemander un email pour un compte déjà vérifié ne renvoie rien', function () {
    Notification::fake();
    $user = User::factory()->create(); // vérifié par défaut

    $this->postJson('/api/v1/auth/resend-verification', ['email' => $user->email])
        ->assertOk()->assertJsonPath('success', true);

    Notification::assertNothingSent();
});

test('le renvoi répond AVANT d\'envoyer : sa durée ne dit pas si un compte attend sa confirmation', function () {
    Notification::fake();
    $user = User::factory()->unverified()->create();
    $sentAtResponse = null;
    Event::listen(RequestHandled::class, function () use ($user, &$sentAtResponse): void {
        $sentAtResponse = Notification::sent($user, VerifyApiEmail::class)->count();
    });

    $this->postJson('/api/v1/auth/resend-verification', ['email' => $user->email])->assertOk();

    expect($sentAtResponse)->toBe(0);
    Notification::assertSentTo($user, VerifyApiEmail::class);
});

test('un renvoi dont l\'envoi échoue répond comme les autres, et le journal ne garde pas l\'adresse', function () {
    $user = User::factory()->unverified()->create();
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('smtp '.$user->email));
    Log::spy();

    $this->postJson('/api/v1/auth/resend-verification', ['email' => $user->email])
        ->assertOk()->assertJsonPath('success', true);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => $context === ['exception' => RuntimeException::class]
            && ! str_contains($message, $user->email)
    );
});

// --- Login ---

// Porté de 15 min à 1 h le 02/10/2026 (docs/DECISIONS.md) : un retour discret à 15 min
// rouvrirait le chemin de renouvellement à chaque quart d'heure de jeu.
test('le jeton d\'accès émis à la connexion vit une heure', function () {
    User::factory()->create(['email' => 'duree@test.com', 'password' => bcrypt('password123')]);

    $expiresIn = $this->postJson('/api/v1/auth/login', [
        'email' => 'duree@test.com',
        'password' => 'password123',
    ])->assertOk()->json('expires_in');

    expect($expiresIn)->toBeGreaterThan(3500)->toBeLessThanOrEqual(3600);
});

test('un utilisateur peut se connecter avec son email', function () {
    $user = User::factory()->create(['email' => 'artifice@test.com', 'password' => bcrypt('password123')]);

    $response = $this->postJson('/api/v1/auth/login', [
        'email' => 'artifice@test.com',
        'password' => 'password123',
    ]);

    $response->assertOk()
        ->assertJsonStructure(['success', 'access_token', 'refresh_token', 'expires_in', 'user' => ['id', 'email', 'is_admin', 'characters']])
        ->assertJsonPath('success', true)
        ->assertJsonPath('user.email', 'artifice@test.com')
        ->assertJsonPath('user.is_admin', false);
});

test('la connexion indique is_admin=true pour un compte avec le rôle admin', function () {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $user = User::factory()->create(['password' => bcrypt('password123')]);
    $user->assignRole('admin');

    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password123',
    ])->assertOk()->assertJsonPath('user.is_admin', true);
});

test('le login échoue si l\'email n\'est pas vérifié', function () {
    $user = User::factory()->unverified()->create(['password' => bcrypt('password123')]);

    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password123',
    ])->assertStatus(403)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Email non vérifié.');
});

test('le login échoue avec un mauvais mot de passe', function () {
    $user = User::factory()->create(['password' => bcrypt('password123')]);

    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'mauvais',
    ])->assertStatus(401)->assertJsonPath('success', false);
});

test('le login échoue avec un email inconnu', function () {
    $this->postJson('/api/v1/auth/login', [
        'email' => 'inconnu@test.com',
        'password' => 'password123',
    ])->assertStatus(401)->assertJsonPath('success', false);
});

test('la connexion retourne la liste des personnages du compte', function () {
    $user = User::factory()->create(['password' => bcrypt('password123')]);
    $city = City::factory()->create();
    $user->characters()->create(['pseudo' => 'Artifice', 'city_id' => $city->id, 'is_validated' => true]);
    $user->characters()->create(['pseudo' => 'Buldo', 'city_id' => $city->id, 'is_validated' => false]);

    $response = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password123',
    ]);

    $response->assertOk();
    expect($response->json('user.characters'))->toHaveCount(2);
});

// --- Me ---

test('un utilisateur authentifié peut récupérer son profil avec ses personnages', function () {
    $user = User::factory()->create();
    $city = City::factory()->create();
    $user->characters()->create(['pseudo' => 'Artifice', 'city_id' => $city->id, 'is_validated' => false]);

    Passport::actingAs($user);
    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('user.email', $user->email)
        ->assertJsonPath('user.is_admin', false)
        ->assertJsonPath('user.characters.0.pseudo', 'Artifice');
});

test('/me retourne une liste vide si le compte n\'a pas encore de personnage', function () {
    $user = User::factory()->create();

    Passport::actingAs($user);
    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('user.characters', []);
});

test('/me retourne 401 sans token', function () {
    $this->getJson('/api/v1/auth/me')->assertStatus(401);
});

// --- Logout ---

test('un utilisateur peut se déconnecter', function () {
    $user = User::factory()->create();
    // Token personnel réellement persisté (contrairement à Passport::actingAs, en mémoire
    // seulement) : logout() appelle ->token()->revoke(), qui a besoin d'une ligne DB réelle.
    $token = $user->createToken('api-token')->accessToken;

    $this->withToken($token)
        ->postJson('/api/v1/auth/logout')
        ->assertOk()
        ->assertJsonPath('success', true);
});

// --- Refresh ---

test('un utilisateur peut rafraîchir son token via le refresh_token', function () {
    $user = User::factory()->create(['password' => bcrypt('password123')]);

    $login = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password123',
    ]);

    $response = $this->postJson('/api/v1/auth/refresh', [
        'refresh_token' => $login->json('refresh_token'),
    ]);

    $response->assertOk()
        ->assertJsonStructure(['success', 'access_token', 'refresh_token', 'expires_in'])
        ->assertJsonPath('success', true);

    expect($response->json('access_token'))->not->toBe($login->json('access_token'));
});

test('le refresh échoue avec un refresh_token invalide', function () {
    $this->postJson('/api/v1/auth/refresh', [
        'refresh_token' => 'invalide',
    ])->assertStatus(401)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Session expirée, reconnecte-toi.');
});

// oauth_refresh_tokens n'a pas de colonne created_at (stub Passport standard) : on retrouve
// la ligne exacte par access_token_id (même technique que
// AuthController::shortenRefreshTokenExpiration) plutôt que par un tri approximatif.
function refreshTokenFor(string $accessToken): RefreshToken
{
    $payload = json_decode(base64_decode(strtr(explode('.', $accessToken)[1] ?? '', '-_', '+/')), true);

    return RefreshToken::where('access_token_id', $payload['jti'])->firstOrFail();
}

test('remember_me=false raccourcit l\'expiration du refresh token à 12h, contre 30 jours si coché', function () {
    $user = User::factory()->create(['password' => bcrypt('password123')]);

    $withoutRememberMe = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password123',
        'remember_me' => false,
    ]);
    $shortLived = refreshTokenFor($withoutRememberMe->json('access_token'));

    $withRememberMe = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password123',
        'remember_me' => true,
    ]);
    $longLived = refreshTokenFor($withRememberMe->json('access_token'));

    expect($shortLived->expires_at)->toBeLessThan(now()->addDay());
    expect($longLived->expires_at)->toBeGreaterThan(now()->addDays(29));
});

// --- Suppression de compte (art. 17 RGPD) ---

test('un utilisateur peut supprimer son compte avec son mot de passe', function () {
    $user = User::factory()->create(['password' => bcrypt('password123')]);
    $city = City::factory()->create();
    $user->characters()->create(['pseudo' => 'Artifice', 'city_id' => $city->id, 'is_validated' => true]);

    // Vrai couple access+refresh token : on veut vérifier que les deux disparaissent, ce que
    // Passport::actingAs (en mémoire) ne permettrait pas de contrôler.
    $login = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password123',
    ]);
    $refreshToken = refreshTokenFor($login->json('access_token'));

    $this->withToken($login->json('access_token'))
        ->deleteJson('/api/v1/auth/account', ['password' => 'password123'])
        ->assertNoContent();

    $this->assertDatabaseMissing('users', ['id' => $user->id]);
    $this->assertDatabaseMissing('characters', ['user_id' => $user->id]);
    $this->assertDatabaseMissing('oauth_access_tokens', ['user_id' => $user->id]);
    $this->assertDatabaseMissing('oauth_refresh_tokens', ['id' => $refreshToken->id]);
});

test('la suppression efface le jeton de réinitialisation de mot de passe', function () {
    // Écart constaté en prod le 19/09/2026 : la table est clé par email, sans FK vers users,
    // donc ni la cascade ni le reste de destroyAccount() ne la touchaient — une adresse email
    // survivait à un effacement art. 17, contre ce que promet /legal/privacy §5.
    $user = User::factory()->create(['password' => bcrypt('password123')]);
    Password::broker()->createToken($user);

    $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);

    Passport::actingAs($user);
    $this->deleteJson('/api/v1/auth/account', ['password' => 'password123'])
        ->assertNoContent();

    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
});

test('la suppression efface les codes OAuth d\'autorisation et de device du compte', function () {
    // Le projet n'utilise ni l'un ni l'autre de ces grants, mais Passport expose leurs routes
    // par défaut et leur user_id n'est qu'une colonne indexée : rien ne garantit que ces tables
    // restent vides.
    $user = User::factory()->create(['password' => bcrypt('password123')]);
    $autre = User::factory()->create();
    $client = (string) Str::uuid();

    foreach ([$user->id, $autre->id] as $userId) {
        DB::table('oauth_auth_codes')->insert([
            'id' => "auth-code-{$userId}", 'user_id' => $userId, 'client_id' => $client,
            'scopes' => '[]', 'revoked' => false, 'expires_at' => now()->addHour(),
        ]);
        DB::table('oauth_device_codes')->insert([
            'id' => "device-code-{$userId}", 'user_id' => $userId, 'client_id' => $client,
            'user_code' => "CODE{$userId}", 'scopes' => '[]', 'revoked' => false,
            'expires_at' => now()->addHour(),
        ]);
    }

    Passport::actingAs($user);
    $this->deleteJson('/api/v1/auth/account', ['password' => 'password123'])
        ->assertNoContent();

    $this->assertDatabaseMissing('oauth_auth_codes', ['user_id' => $user->id]);
    $this->assertDatabaseMissing('oauth_device_codes', ['user_id' => $user->id]);

    // Le nettoyage ne déborde pas sur les autres comptes.
    $this->assertDatabaseHas('oauth_auth_codes', ['user_id' => $autre->id]);
    $this->assertDatabaseHas('oauth_device_codes', ['user_id' => $autre->id]);
});

test('la suppression détache les rôles et les permissions Spatie du compte', function () {
    // Aucune ligne dans destroyAccount() ne les vise : c'est le hook `deleting` des traits
    // HasRoles / HasPermissions qui s'en charge. Vérifié ici plutôt que supposé — le hook
    // `bootHasRoles` ne détache que les rôles, ce sont bien deux traits distincts qui couvrent
    // les deux tables.
    $user = User::factory()->create(['password' => bcrypt('password123')]);
    Role::firstOrCreate(['name' => 'testeur', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'consulter-le-tresor', 'guard_name' => 'web']);
    $user->assignRole('testeur');
    $user->givePermissionTo('consulter-le-tresor');

    $this->assertDatabaseHas('model_has_roles', ['model_id' => $user->id, 'model_type' => User::class]);
    $this->assertDatabaseHas('model_has_permissions', ['model_id' => $user->id, 'model_type' => User::class]);

    Passport::actingAs($user);
    $this->deleteJson('/api/v1/auth/account', ['password' => 'password123'])
        ->assertNoContent();

    $this->assertDatabaseMissing('model_has_roles', ['model_id' => $user->id, 'model_type' => User::class]);
    $this->assertDatabaseMissing('model_has_permissions', ['model_id' => $user->id, 'model_type' => User::class]);
});

test('la suppression échoue avec un mot de passe incorrect et ne touche à rien', function () {
    $user = User::factory()->create(['password' => bcrypt('password123')]);
    $city = City::factory()->create();
    $user->characters()->create(['pseudo' => 'Buldo', 'city_id' => $city->id, 'is_validated' => true]);

    Passport::actingAs($user);
    $this->deleteJson('/api/v1/auth/account', ['password' => 'mauvais-mot-de-passe'])
        ->assertStatus(403)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Mot de passe incorrect.');

    $this->assertDatabaseHas('users', ['id' => $user->id]);
    $this->assertDatabaseHas('characters', ['user_id' => $user->id, 'pseudo' => 'Buldo']);
});

test('la suppression exige le mot de passe', function () {
    $user = User::factory()->create();

    Passport::actingAs($user);
    $this->deleteJson('/api/v1/auth/account', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors('password');

    $this->assertDatabaseHas('users', ['id' => $user->id]);
});

test('la suppression de compte retourne 401 sans token', function () {
    $user = User::factory()->create(['password' => bcrypt('password123')]);

    $this->deleteJson('/api/v1/auth/account', ['password' => 'password123'])
        ->assertStatus(401);

    $this->assertDatabaseHas('users', ['id' => $user->id]);
});

test('la suppression ne porte que sur le compte du porteur du jeton', function () {
    $victime = User::factory()->create(['password' => bcrypt('password123')]);
    $city = City::factory()->create();
    $victime->characters()->create(['pseudo' => 'Innocent', 'city_id' => $city->id, 'is_validated' => true]);

    $attaquant = User::factory()->create(['password' => bcrypt('password123')]);

    Passport::actingAs($attaquant);
    // Aucun identifiant n'est accepté : ni en body, ni dans l'URL (la route n'existe pas).
    $this->deleteJson('/api/v1/auth/account', [
        'password' => 'password123',
        'user_id' => $victime->id,
        'id' => $victime->id,
    ])->assertNoContent();

    $this->deleteJson("/api/v1/auth/account/{$victime->id}", ['password' => 'password123'])
        ->assertStatus(404);

    $this->assertDatabaseMissing('users', ['id' => $attaquant->id]);
    $this->assertDatabaseHas('users', ['id' => $victime->id]);
    $this->assertDatabaseHas('characters', ['user_id' => $victime->id, 'pseudo' => 'Innocent']);
});

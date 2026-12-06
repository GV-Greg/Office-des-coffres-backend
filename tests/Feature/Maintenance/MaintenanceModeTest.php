<?php

// Mode maintenance (18/11/2026).
//
// Le fichier `storage/framework/down` est celui de `artisan down` : on l'écrit par le même
// mécanisme (`maintenanceMode()->activate`) et on le retire après chaque test.

use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;

const MAINTENANCE_SECRET = 'secret-de-test-aaaaaaaaaaaaaaaaaaaaaaaa';

function closeTheOffice(array $overrides = []): void
{
    app()->maintenanceMode()->activate(array_merge([
        'except' => [],
        'redirect' => null,
        'retry' => 300,
        'refresh' => null,
        'secret' => MAINTENANCE_SECRET,
        'status' => 503,
        'template' => null,
    ], $overrides));
}

afterEach(function () {
    if (app()->maintenanceMode()->active()) {
        app()->maintenanceMode()->deactivate();
    }
});

test('ouvert, l\'API répond normalement', function () {
    $this->getJson('/api/v1/map')->assertOk();
});

test('fermé, l\'API répond 503 en JSON avec Retry-After', function () {
    closeTheOffice();

    $this->getJson('/api/v1/map')
        ->assertStatus(503)
        ->assertHeader('Retry-After', '300')
        ->assertExactJson(['success' => false, 'message' => 'maintenance', 'retry_after' => 300]);
});

test('le 503 JSON porte les en-têtes CORS : sans eux le site ne verrait qu\'une erreur réseau', function () {
    config(['cors.allowed_origins' => ['https://officedescoffres.creacube.be']]);
    closeTheOffice();

    $this->getJson('/api/v1/map', ['Origin' => 'https://officedescoffres.creacube.be'])
        ->assertStatus(503)
        ->assertHeader('Access-Control-Allow-Origin', 'https://officedescoffres.creacube.be');
});

test('le préflight CORS passe aussi', function () {
    config(['cors.allowed_origins' => ['https://officedescoffres.creacube.be']]);
    closeTheOffice();

    $this->call('OPTIONS', '/api/v1/auth/me', server: [
        'HTTP_ORIGIN' => 'https://officedescoffres.creacube.be',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization',
    ])->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'https://officedescoffres.creacube.be');
});

test('l\'ancien en-tête X-Maintenance-Bypass ne donne plus accès, même avec le bon secret (retiré le 06/12/2026)', function () {
    closeTheOffice();

    foreach ([MAINTENANCE_SECRET, 'mauvais-secret', ''] as $given) {
        $this->getJson('/api/v1/map', ['X-Maintenance-Bypass' => $given])->assertStatus(503);
    }
});

test('un fichier sans secret ne se laisse jamais contourner', function () {
    closeTheOffice(['secret' => null]);

    $this->getJson('/api/v1/map', ['X-Maintenance-Bypass' => ''])->assertStatus(503);
    $this->getJson('/api/v1/map')->assertStatus(503);
});

test('le bypass natif de Laravel (/{secret}, cookie) reste en place pour le panneau Blade', function () {
    closeTheOffice();

    $response = $this->get('/'.MAINTENANCE_SECRET);

    $response->assertRedirect();
    expect($response->headers->getCookies())->not->toBeEmpty();
});

test('hors API, la réponse n\'est pas le JSON de l\'API (panneau Blade : page 503 standard)', function () {
    closeTheOffice();

    $response = $this->get('/login');

    $response->assertStatus(503);
    expect($response->headers->get('Content-Type'))->not->toContain('json');
});

test('le fichier que produit scripts/maintenance.sh est accepté tel quel par Laravel', function () {
    $json = shell_exec('MAINTENANCE_SECRET='.escapeshellarg(MAINTENANCE_SECRET).' bash '.escapeshellarg(base_path('scripts/maintenance.sh')).' payload');

    $data = json_decode((string) $json, true);
    expect($data)->toBeArray()
        ->and($data['secret'])->toBe(MAINTENANCE_SECRET)
        ->and($data['status'])->toBe(503);

    file_put_contents(storage_path('framework/down'), $json);

    $this->getJson('/api/v1/map')->assertStatus(503)->assertHeader('Retry-After', '300');
});

test('le script refuse un secret qui casserait le JSON ou l\'URL', function () {
    foreach (['', 'court', str_repeat('a', 31), 'a"b-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'avec espace aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'] as $secret) {
        $out = shell_exec('MAINTENANCE_SECRET='.escapeshellarg($secret).' bash '.escapeshellarg(base_path('scripts/maintenance.sh')).' payload 2>&1');

        expect($out)->toContain('MAINTENANCE_SECRET');
    }
});

test('le script accepte exactement 32 caractères, pas un de moins', function () {
    $run = fn (string $secret) => shell_exec('MAINTENANCE_SECRET='.escapeshellarg($secret).' bash '.escapeshellarg(base_path('scripts/maintenance.sh')).' payload 2>&1');

    expect($run(str_repeat('a', 32)))->toContain('"secret":"'.str_repeat('a', 32).'"')
        ->and($run(str_repeat('a', 31)))->toContain('32 caractères minimum');
});

test('le déploiement contrôle le secret avant de fermer l\'Office', function () {
    $deploy = file_get_contents(base_path('.github/workflows/deploy.yml'));

    expect(strpos($deploy, 'scripts/maintenance.sh payload'))->toBeInt()
        ->toBeLessThan(strpos($deploy, 'scripts/maintenance.sh status'));
});

test('le déploiement ferme l\'Office avant l\'envoi et le rouvre après', function () {
    $deploy = file_get_contents(base_path('.github/workflows/deploy.yml'));

    $close = strpos($deploy, 'scripts/maintenance.sh down');
    $verify = strpos($deploy, '- name: Vérifier le certificat du serveur');
    $upload = strpos($deploy, '- name: Deploy files');
    $reopen = strpos($deploy, 'scripts/maintenance.sh up');
    $probes = strpos($deploy, 'Vérifier la redirection vers l\'origine canonique');

    // Un certificat refusé arrête tout AVANT la fermeture : l'Office reste ouvert, rien n'est envoyé.
    expect($verify)->toBeInt()->toBeLessThan($close)
        ->and($close)->toBeInt()->toBeLessThan($upload)
        ->and($reopen)->toBeInt()->toBeGreaterThan($upload)->toBeLessThan($probes);

    // Un Office déjà fermé reste fermé : les sondes (200 attendu) sont alors ignorées.
    expect($deploy)->toContain("steps.maintenance.outputs.mode != 'held'");
});

// Incident du 18/11/2026 (back #89) : un `: ` non protégé dans un `run: echo "…"` rendait deploy.yml
// invalide — GitHub rejette alors le workflow sans lancer aucun job, et plus aucun push sur main ne
// se déploie. Ce que la CI ne voit pas, ce test le voit.
test('les workflows se lisent comme du YAML valide, avec les étapes de maintenance', function () {
    foreach (['deploy', 'maintenance', 'tests'] as $name) {
        $workflow = Yaml::parseFile(base_path(".github/workflows/{$name}.yml"));

        expect($workflow)->toBeArray()->toHaveKey('jobs');
    }

    $steps = collect(Yaml::parseFile(base_path('.github/workflows/deploy.yml'))['jobs']['deploy']['steps'])->pluck('name');

    expect($steps->all())->toContain('Fermer l\'Office (mode maintenance)', 'Rouvrir l\'Office', 'Vérifier le certificat du serveur', 'Deploy files');
});

// Accès administrateur sur la page 503 du panneau Blade (Greg, 18/11/2026).
test('pendant une maintenance, la page 503 du panneau propose l\'accès administrateur', function () {
    closeTheOffice();

    $response = $this->get('/login');

    $response->assertStatus(503)
        ->assertSee('Maintenance en cours')
        ->assertSee('Accès administrateur')
        ->assertSee('Secret de maintenance')
        // Le secret n'est écrit nulle part dans la page : le navigateur l'ajoute à l'adresse.
        ->assertDontSee(MAINTENANCE_SECRET);
    expect($response->headers->get('Content-Type'))->toContain('text/html');
});

test('un 503 qui n\'est pas une maintenance n\'a ni formulaire ni secret à saisir', function () {
    Route::get('/_503-hors-maintenance', fn () => abort(503));

    $this->get('/_503-hors-maintenance')
        ->assertStatus(503)
        ->assertSee('Service indisponible')
        ->assertDontSee('Accès administrateur')
        ->assertDontSee('maintenance-bypass');
});

test('l\'adresse /{secret} saisie dans le formulaire pose le cookie et ouvre le panneau', function () {
    closeTheOffice();

    $this->get('/'.MAINTENANCE_SECRET)->assertRedirect();

    $cookie = collect($this->get('/'.MAINTENANCE_SECRET)->headers->getCookies())->first(fn ($c) => $c->getName() === 'laravel_maintenance');
    expect($cookie)->not->toBeNull();

    $this->withUnencryptedCookie('laravel_maintenance', $cookie->getValue())->get('/login')->assertOk();
});

test('la vue 503 n\'affecte pas l\'API : elle répond toujours en JSON', function () {
    closeTheOffice();

    $this->getJson('/api/v1/map')->assertStatus(503)->assertJson(['message' => 'maintenance']);
});

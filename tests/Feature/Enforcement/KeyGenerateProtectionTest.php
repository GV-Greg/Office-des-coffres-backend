<?php

use Symfony\Component\Yaml\Yaml;

/*
|--------------------------------------------------------------------------
| Garde-fou — `php artisan key:generate` est refusée en production
|--------------------------------------------------------------------------
|
| Corrections du contrôleur, lot 4. Laravel 13 résout la commande par sa classe, plus par l'alias `command.key.generate` :
| le blocage posé sur l'alias ne s'exécutait plus. `key:generate --force` en production déconnecte tout le monde ;
| ce test échoue si la commande y redevient utilisable.
|
| 🔴 Le fichier d'environnement du test est un FAUX, dans un dossier jetable : si le blocage cédait, la commande
| écrirait dans ce faux fichier, jamais dans le vrai `.env`.
*/

beforeEach(function () {
    $this->envDir = sys_get_temp_dir().'/odc-keygen-'.bin2hex(random_bytes(6));
    mkdir($this->envDir);
    file_put_contents($this->envDir.'/.env', "APP_KEY=base64:FAUSSE-CLE-D-ESSAI\n");
    $this->app->useEnvironmentPath($this->envDir);
    $this->app->loadEnvironmentFrom('.env');
});

afterEach(function () {
    @unlink($this->envDir.'/.env');
    @rmdir($this->envDir);
});

test('en production, key:generate est refusée, --force compris, et n\'écrit rien', function () {
    $this->app->detectEnvironment(fn () => 'production');

    $this->artisan('key:generate', ['--force' => true])
        ->expectsOutputToContain('key:generate est désactivée en production')
        ->assertFailed();

    expect(file_get_contents($this->envDir.'/.env'))->toBe("APP_KEY=base64:FAUSSE-CLE-D-ESSAI\n");
});

test('hors production, key:generate reste celle de Laravel', function () {
    $this->artisan('key:generate', ['--show' => true])->assertSuccessful();

    expect(file_get_contents($this->envDir.'/.env'))->toBe("APP_KEY=base64:FAUSSE-CLE-D-ESSAI\n");
});

// Le fichier de référence `.env.example` déclare APP_ENV=production : un poste jetable (CI) ou neuf qui le copie puis lance `key:generate`
// se ferait refuser (constaté sur la back #153 : les jobs « Backend (Pest) » et « Migrations » échouaient avant leurs tests). Chaque appel
// que la CI en fait change donc l'environnement pour cette étape seule, jamais dans le fichier.
test('chaque étape de la CI qui lance key:generate le fait avec APP_ENV=local', function () {
    $steps = collect(Yaml::parseFile(dirname(__DIR__, 3).'/.github/workflows/tests.yml')['jobs'])
        ->flatMap(fn (array $job) => $job['steps'] ?? [])
        ->filter(fn (array $step) => str_contains($step['run'] ?? '', 'key:generate'));

    expect($steps)->not->toBeEmpty()
        ->and($steps->every(fn (array $step) => ($step['env']['APP_ENV'] ?? null) === 'local'))->toBeTrue();
});

test('le script d\'entrée du conteneur de développement génère la clé avec APP_ENV=local, seulement quand le .env n\'en a pas', function () {
    $script = file_get_contents(dirname(__DIR__, 3).'/docker-entrypoint.sh');

    expect($script)->toContain("grep '^APP_KEY=base64:' .env")
        ->toContain('APP_ENV=local php artisan key:generate --force');
});

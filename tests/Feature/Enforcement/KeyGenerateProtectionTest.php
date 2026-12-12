<?php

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

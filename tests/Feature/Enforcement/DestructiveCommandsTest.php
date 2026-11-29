<?php

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\DB;

// En production, aucune commande ne doit pouvoir vider la base, --force compris.

afterEach(function () {
    DB::prohibitDestructiveCommands(false);
});

test('les commandes destructrices de base sont refusées en production', function (string $command) {
    $this->app['env'] = 'production';
    (new AppServiceProvider($this->app))->boot();

    // Connexion inexistante : même si l'interdiction sautait, rien ne pourrait être effacé.
    $this->artisan($command, ['--database' => 'connexion-inexistante', '--force' => true])
        ->expectsOutputToContain('prohibited')
        ->assertFailed();
})->with(['db:wipe', 'migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback']);

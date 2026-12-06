<?php

// Un préflight non mis en cache ajoute un aller-retour complet à chaque appel d'API du front
// (mesure prod du 28/09/2026 : ~400 ms chacun). La valeur vit dans config/cors.php, elle se perd
// sans bruit au premier config:cache mal fait — d'où ce test.

test('le préflight CORS d\'une route d\'API est mis en cache 24 h par le navigateur', function () {
    config(['cors.allowed_origins' => ['https://officedescoffres.creacube.be']]);

    $response = $this->call('OPTIONS', '/api/v1/auth/me', server: [
        'HTTP_ORIGIN' => 'https://officedescoffres.creacube.be',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization',
    ]);

    $response->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'https://officedescoffres.creacube.be')
        ->assertHeader('Access-Control-Max-Age', '86400');
});

// Les identifiants (cookie de laissez-passer de maintenance) ne sont admis que d'une origine EXPLICITE : avec `supports_credentials` à vrai,
// une origine `*` ferait répéter n'importe quelle origine avec les identifiants. Le garde-fou est ici (config/cors.php) et dans l'exemple d'env.

test('les identifiants sont admis pour le site des joueurs, jamais pour une autre origine', function () {
    config(['cors.allowed_origins' => ['https://officedescoffres.creacube.be']]);

    $this->getJson('/api/v1/map', ['Origin' => 'https://officedescoffres.creacube.be'])
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', 'https://officedescoffres.creacube.be')
        ->assertHeader('Access-Control-Allow-Credentials', 'true');

    // Une seule origine autorisée : la bibliothèque répond toujours par CETTE origine, que le navigateur compare à la sienne et refuse si elle diffère.
    $this->getJson('/api/v1/map', ['Origin' => 'https://autre-site.example'])
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', 'https://officedescoffres.creacube.be');

    // Plusieurs origines : l'origine de la demande n'est répétée que si elle figure dans la liste.
    config(['cors.allowed_origins' => ['https://officedescoffres.creacube.be', 'https://recette.creacube.be']]);
    $this->getJson('/api/v1/map', ['Origin' => 'https://autre-site.example'])
        ->assertOk()
        ->assertHeaderMissing('Access-Control-Allow-Origin');
});

test('l\'exemple d\'environnement ne laisse jamais `*` comme origine : les identifiants l\'exigent explicite', function () {
    $example = file_get_contents(base_path('.env.example'));

    expect(config('cors.supports_credentials'))->toBeTrue()
        ->and($example)->toMatch('/^CORS_ALLOWED_ORIGINS=https:\/\/\S+$/m')
        ->and($example)->not->toMatch('/^CORS_ALLOWED_ORIGINS=\*/m');
});

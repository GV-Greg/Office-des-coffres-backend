<?php

// Garde-fous des workflows : aucune action tierce désignée par une étiquette déplaçable, un jeton
// GitHub en lecture seule, et jamais d'envoi FTP en clair vers la production.

function workflowFiles(): array
{
    // Pas de base_path() : tests/Unit n'a pas le TestCase Laravel (voir tests/Pest.php).
    $files = glob(dirname(__DIR__, 3).'/.github/workflows/*.yml');

    return array_combine(array_map('basename', $files), array_map(fn (string $file) => [$file], $files));
}

test('les workflows sont lus', function () {
    expect(array_keys(workflowFiles()))->toContain('deploy.yml', 'maintenance.yml', 'tests.yml');
});

test('chaque action est désignée par son commit complet, version en commentaire', function (string $file) {
    preg_match_all('/^\s*(?:- )?uses:\s*(.+?)\s*$/m', file_get_contents($file), $found);

    $loose = array_filter($found[1], fn (string $uses) => ! str_starts_with($uses, './')
        && ! preg_match('/^[\w.-]+\/[\w.\/-]+@[0-9a-f]{40} # v?\d+\.\d+\.\d+$/', $uses));

    expect(array_values($loose))->toBe([]);
})->with(workflowFiles());

test('le jeton GitHub est en lecture seule', function (string $file) {
    $content = str_replace("\r\n", "\n", file_get_contents($file));

    expect($content)->toContain("\npermissions:\n  contents: read\n")
        ->and(substr_count($content, 'permissions:'))->toBe(1);
})->with(workflowFiles());

test('l\'envoi du déploiement exige le chiffrement', function () {
    $deploy = file_get_contents(workflowFiles()['deploy.yml'][0]);

    expect(substr_count($deploy, 'uses: SamKirkland/FTP-Deploy-Action@'))->toBe(1)
        ->and($deploy)->toMatch('/^\s+protocol: ftps\r?$/m');
});

test('la maintenance exige le chiffrement', function () {
    $script = file_get_contents(dirname(__DIR__, 3).'/scripts/maintenance.sh');

    expect($script)->toContain('--ssl-reqd')
        ->and(substr_count($script, 'CURL=('))->toBe(1);
});

function deployJobs(): array
{
    return Symfony\Component\Yaml\Yaml::parseFile(workflowFiles()['deploy.yml'][0])['jobs'];
}

test('la construction ne reçoit aucun secret', function () {
    expect(json_encode(deployJobs()['build']))->not->toContain('secrets');
});

test('le job qui détient les secrets n\'installe ni ne construit aucun paquet', function () {
    $commands = implode("\n", array_column(deployJobs()['deploy']['steps'], 'run'));

    expect(deployJobs()['deploy']['needs'])->toBe('build')
        ->and($commands)->not->toMatch('/\b(npm|npx|yarn|pnpm|composer)\b/');
});

test('seul le dossier construit est extrait, et contrôlé avant la fermeture et l\'envoi', function () {
    $steps = array_column(deployJobs()['deploy']['steps'], null, 'name');
    $names = array_keys($steps);

    expect($steps['Recevoir le résultat de la construction']['with']['path'])->toStartWith('${{ runner.temp }}/')
        ->and($steps['Déballer et contrôler les ressources']['run'])
        ->toContain('assets.tar" public/build', 'public/build/manifest.json')
        ->and(array_search('Déballer et contrôler les ressources', $names, true))
        ->toBeLessThan(array_search('Fermer l\'Office (mode maintenance)', $names, true));
});

test('les actions épinglées restent suivies, sauf l\'action d\'envoi', function () {
    $config = Symfony\Component\Yaml\Yaml::parseFile(dirname(__DIR__, 3).'/.github/dependabot.yml');
    $actions = array_column($config['updates'], null, 'package-ecosystem')['github-actions'];

    expect($actions['directory'])->toBe('/')
        ->and($actions['schedule']['interval'])->toBe('monthly')
        ->and($actions['groups'])->toHaveCount(1)
        ->and($actions['ignore'])->toBe([['dependency-name' => 'SamKirkland/FTP-Deploy-Action']]);
});

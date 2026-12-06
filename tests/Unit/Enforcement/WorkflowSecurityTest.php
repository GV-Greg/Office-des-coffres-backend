<?php

// Garde-fous des workflows : aucune action tierce désignée par une étiquette déplaçable, un jeton
// GitHub en lecture seule, et jamais d'envoi FTP en clair vers la production.

const SEND_ACTION = 'GV-Greg/Office-des-coffres-vuejs/.github/actions/deploy-site';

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

    // Une seule action sans numéro de version : celle d'envoi, dans le dépôt du frontend (désignée par la PR
    // d'origine, `# front #NNN`).
    $loose = array_filter($found[1], fn (string $uses) => ! str_starts_with($uses, './')
        && ! preg_match('/^[\w.-]+\/[\w.\/-]+@[0-9a-f]{40} # v?\d+\.\d+\.\d+$/', $uses)
        && ! preg_match('/^'.preg_quote(SEND_ACTION, '/').'@[0-9a-f]{40} # front #\d+$/', $uses));

    expect(array_values($loose))->toBe([]);
})->with(workflowFiles());

test('le jeton GitHub est en lecture seule', function (string $file) {
    $content = str_replace("\r\n", "\n", file_get_contents($file));

    expect($content)->toContain("\npermissions:\n  contents: read\n")
        ->and(substr_count($content, 'permissions:'))->toBe(1);
})->with(workflowFiles());

test('l\'envoi du déploiement passe par l\'action du frontend : vérification du certificat puis envoi', function () {
    $deploy = file_get_contents(workflowFiles()['deploy.yml'][0]);

    expect(substr_count($deploy, 'uses: '.SEND_ACTION.'@'))->toBe(2) // `pin` puis l'envoi
        ->and($deploy)->not->toMatch('/uses: SamKirkland/') // citée en commentaire, plus utilisée
        ->and($deploy)->toContain('command: pin')
        ->and(substr_count($deploy, 'expected-name: ${{ secrets.FTP_CERT_NAME }}'))->toBe(2)
        ->and($deploy)->toMatch('/server-dir: \/back\/\r?$/m');
});

test('la maintenance exige le chiffrement et la clé épinglée', function () {
    $script = file_get_contents(dirname(__DIR__, 3).'/scripts/maintenance.sh');

    expect($script)->toContain('--ssl-reqd')
        ->and($script)->toContain('--pinnedpubkey "$FTP_PINNED_PUBKEY"')
        ->and($script)->toContain("--proto '=ftp'")
        ->and(substr_count($script, 'CURL=('))->toBe(1);
});

test('la maintenance ne désactive jamais la vérification du certificat', function () {
    $code = preg_replace('/^\s*#.*$/m', '', file_get_contents(dirname(__DIR__, 3).'/scripts/maintenance.sh'));

    expect($code)->not->toMatch('/--insecure|\s-k\s|--proxy-insecure/')
        ->and($code)->toContain('--cacert')
        ->and($code)->toContain('--connect-to');
});

test('les deux workflows donnent à maintenance.sh la chaîne et le nom relevés par la commande pin', function () {
    foreach (['deploy.yml', 'maintenance.yml'] as $name) {
        $content = file_get_contents(workflowFiles()[$name][0]);
        $blocks = substr_count($content, 'FTP_PINNED_PUBKEY: ${{ steps.pin.outputs.pinned-pubkey }}');

        expect($blocks)->toBeGreaterThan(0)
            ->and(substr_count($content, 'FTP_CERT_NAME_FILE: ${{ steps.pin.outputs.cert-name-file }}'))->toBe($blocks)
            ->and(substr_count($content, 'FTP_CERT_CHAIN_FILE: ${{ steps.pin.outputs.cert-chain-file }}'))->toBe($blocks);
    }
});

/** Les versions de l'action d'envoi (commit complet) citées dans les deux workflows. */
function sendActionCommits(): array
{
    $commits = [];
    foreach (['deploy.yml', 'maintenance.yml'] as $name) {
        preg_match_all('/uses: '.preg_quote(SEND_ACTION, '/').'@([0-9a-f]{40})/', file_get_contents(workflowFiles()[$name][0]), $found);
        $commits[$name] = $found[1];
    }

    return $commits;
}

test('le même commit de l\'action d\'envoi aux trois endroits', function () {
    $commits = sendActionCommits();

    expect($commits['deploy.yml'])->toHaveCount(2)
        ->and($commits['maintenance.yml'])->toHaveCount(1)
        ->and(array_unique(array_merge(...array_values($commits))))->toHaveCount(1);
});

test('la maintenance vérifie le certificat avant de toucher au serveur', function () {
    $steps = array_column(Symfony\Component\Yaml\Yaml::parseFile(workflowFiles()['maintenance.yml'][0])['jobs']['maintenance']['steps'], null, 'name');
    $names = array_keys($steps);

    expect(array_search('Vérifier le certificat du serveur', $names, true))->toBeLessThan(array_search('Appliquer l\'action demandée', $names, true))
        ->and($steps['Appliquer l\'action demandée']['env']['FTP_PINNED_PUBKEY'])->toBe('${{ steps.pin.outputs.pinned-pubkey }}');
});

test('une même file pour le déploiement et la maintenance : un seul à la fois, jamais d\'annulation', function () {
    foreach (['deploy.yml', 'maintenance.yml'] as $name) {
        $workflow = Symfony\Component\Yaml\Yaml::parseFile(workflowFiles()[$name][0]);

        expect($workflow['concurrency'])->toBe(['group' => 'deploy-production', 'queue' => 'max']);
    }
});

test('un délai sur chaque travail qui écrit : une exécution bloquée ne fige pas la file', function () {
    $deploy = Symfony\Component\Yaml\Yaml::parseFile(workflowFiles()['deploy.yml'][0])['jobs'];
    $maintenance = Symfony\Component\Yaml\Yaml::parseFile(workflowFiles()['maintenance.yml'][0])['jobs'];

    expect($deploy['build'])->toHaveKey('timeout-minutes')
        ->and($deploy['deploy'])->toHaveKey('timeout-minutes')
        ->and($maintenance['maintenance'])->toHaveKey('timeout-minutes');
});

test('le contrôle de retard n\'a aucun accès aux identifiants d\'envoi et ne bloque rien', function () {
    $jobs = Symfony\Component\Yaml\Yaml::parseFile(workflowFiles()['deploy.yml'][0])['jobs'];
    $retard = $jobs['retard'];

    expect(preg_match_all('/secrets\.(\w+)/', json_encode($retard), $found))->toBe(1)
        ->and($found[1])->toBe(['DISCORD_ADMIN_WEBHOOK_URL'])
        ->and($retard['continue-on-error'])->toBeTrue()
        ->and($jobs['deploy']['needs'])->toBe('build')
        ->and($jobs['build']['needs'])->toBe('tests'); // rien n'attend le contrôle de retard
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

test('les actions épinglées restent suivies, sauf l\'action d\'envoi du frontend (mise à jour à la main)', function () {
    $config = Symfony\Component\Yaml\Yaml::parseFile(dirname(__DIR__, 3).'/.github/dependabot.yml');
    $actions = array_column($config['updates'], null, 'package-ecosystem')['github-actions'];

    expect($actions['directory'])->toBe('/')
        ->and($actions['schedule']['interval'])->toBe('monthly')
        ->and($actions['groups'])->toHaveCount(1)
        ->and($actions['ignore'])->toBe([['dependency-name' => 'GV-Greg/Office-des-coffres-vuejs*']]);
});

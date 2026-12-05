<?php

// La décision du job « audits » (scripts/audits.php), sur des rapports fabriqués. Hors des suites de
// phpunit.xml, comme tout ce dossier : lancé par controles.yml.

function lancerAudits(array $rapports, array $exceptions = [], string $aujourdhui = '2030-01-10'): array
{
    $dossier = sys_get_temp_dir().'/odc-audits-'.bin2hex(random_bytes(6));
    mkdir($dossier);

    $commande = [PHP_BINARY, dirname(__DIR__, 2).'/scripts/audits.php', "--aujourdhui=$aujourdhui"];
    foreach ($rapports + ['exceptions' => $exceptions] as $option => $contenu) {
        $fichier = "$dossier/$option.json";
        file_put_contents($fichier, is_string($contenu) ? $contenu : json_encode($contenu));
        $commande[] = "--$option=$fichier";
    }

    // Le résumé du travail en cours ne doit pas recevoir les avis inventés ici.
    $environnement = array_diff_key(getenv(), array_flip(['GITHUB_STEP_SUMMARY']));
    $processus = proc_open($commande, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, null, $environnement);
    $sortie = stream_get_contents($tubes[1]).stream_get_contents($tubes[2]);
    $code = proc_close($processus);

    array_map('unlink', glob("$dossier/*"));
    rmdir($dossier);

    return [$code, $sortie];
}

function rapportComposer(?string $gravite): array
{
    return ['advisories' => ['acme/paquet' => [[
        'advisoryId' => 'PKSA-essai', 'packageName' => 'acme/paquet', 'cve' => 'CVE-2030-0001',
        'severity' => $gravite, 'title' => 'Avis d\'essai', 'link' => 'https://example.test/avis',
        'sources' => [['name' => 'GitHub', 'remoteId' => 'GHSA-essa-comp-oser']],
    ]]]];
}

function rapportNpm(string $gravite): array
{
    return ['auditReportVersion' => 2, 'vulnerabilities' => [
        'fautif' => ['severity' => $gravite, 'via' => [[
            'source' => 1, 'name' => 'fautif', 'severity' => $gravite, 'title' => 'Avis d\'essai',
            'url' => 'https://github.com/advisories/GHSA-essa-ipak-nppm',
        ]]],
        'dependant' => ['severity' => $gravite, 'via' => ['fautif']],
    ]];
}

$propre = ['composer' => ['advisories' => []], 'npm' => ['auditReportVersion' => 2, 'vulnerabilities' => []]];

test('aucun avis : rien ne bloque', function () use ($propre) {
    [$code, $sortie] = lancerAudits($propre);

    expect($code)->toBe(0)->and($sortie)->toContain('Audits : 0 avis');
});

test('un avis haut, critique ou sans gravité bloque', function (?string $gravite) {
    [$code, $sortie] = lancerAudits(['composer' => rapportComposer($gravite)]);

    expect($code)->toBe(1)->and($sortie)->toContain('Avis bloquant', 'acme/paquet');
})->with(['high', 'critical', null, '', 'inconnue']);

test('un avis bas ou modéré ne bloque pas', function (string $gravite) {
    [$code] = lancerAudits(['composer' => rapportComposer($gravite)]);

    expect($code)->toBe(0);
})->with(['low', 'medium', 'moderate']);

test('un avis npm n\'est compté qu\'une fois, quel que soit le nombre de dépendants', function () {
    [$code, $sortie] = lancerAudits(['npm' => rapportNpm('high')]);

    expect($code)->toBe(1)->and($sortie)->toContain('Audits : 1 avis, 1 bloquant(s)');
});

test('une exception en cours écarte l\'avis, par n\'importe lequel de ses identifiants', function (string $id) {
    [$code, $sortie] = lancerAudits(['composer' => rapportComposer('high')], [['id' => $id, 'motif' => 'sans correctif', 'expiration' => '2030-03-01']]);

    expect($code)->toBe(0)->and($sortie)->toContain('Avis sous exception');
})->with(['PKSA-essai', 'CVE-2030-0001', 'ghsa-essa-comp-oser']);

test('une exception vaut jusqu\'à sa date comprise, et prévient sept jours avant', function () {
    [$code, $sortie] = lancerAudits(['composer' => rapportComposer('high')], [['id' => 'PKSA-essai', 'motif' => 'm', 'expiration' => '2030-01-10']]);

    expect($code)->toBe(0)->and($sortie)->toContain('::warning::', 'expire dans 0 jour(s)');
});

test('une exception expirée fait échouer, même quand son avis a disparu', function () use ($propre) {
    [$code, $sortie] = lancerAudits($propre, [['id' => 'PKSA-essai', 'motif' => 'm', 'expiration' => '2030-01-09']]);

    expect($code)->toBe(1)->and($sortie)->toContain('Exception expirée');
});

test('une exception sans date, sans motif ou à date impossible est refusée', function (array $exception) use ($propre) {
    [$code] = lancerAudits($propre, [$exception]);

    expect($code)->toBe(2);
})->with([
    'sans date' => [['id' => 'x', 'motif' => 'm']],
    'sans motif' => [['id' => 'x', 'expiration' => '2030-03-01']],
    'date impossible' => [['id' => 'x', 'motif' => 'm', 'expiration' => '2030-02-30']],
]);

test('un rapport illisible ou en erreur n\'est jamais « rien à signaler »', function (array $rapports) {
    [$code] = lancerAudits($rapports);

    expect($code)->toBe(2);
})->with([
    'composer vide' => [['composer' => '']],
    'composer sans liste' => [['composer' => ['abandoned' => []]]],
    'npm en erreur' => [['npm' => ['error' => ['code' => 'ENOTFOUND']]]],
    'npm sans avis lisible' => [['npm' => ['auditReportVersion' => 2, 'vulnerabilities' => ['p' => ['severity' => 'high', 'via' => ['q']]]]]],
]);

<?php

// Lit les rapports de `composer audit --format=json` et de `npm audit --json`, et décide. Bloque : tout avis
// « high » ou « critical », et tout avis SANS gravité indiquée. Une exception (identifiant, motif, date
// d'expiration) écarte un avis jusqu'à cette date comprise ; une exception expirée fait échouer.
// Fermé en cas de doute : rapport illisible ou exception mal formée = échec, jamais « rien à signaler ».
//
// Usage : php scripts/audits.php --exceptions=F [--composer=F] [--npm=F] [--aujourdhui=AAAA-MM-JJ] [--rapport=F]
// Sortie : 0 rien de bloquant ; 1 avis bloquant ou exception expirée ; 2 entrée illisible.

const GRAVITES_ADMISES = ['info', 'low', 'moderate', 'medium'];
const PREAVIS_JOURS = 7;

function lireJson(string $fichier): array
{
    $contenu = is_file($fichier) ? file_get_contents($fichier) : false;
    $json = $contenu === false ? null : json_decode($contenu, true);

    if (! is_array($json)) {
        throw new UnexpectedValueException("rapport absent ou illisible : $fichier");
    }

    return $json;
}

function avisComposer(array $rapport): array
{
    if (! isset($rapport['advisories']) || ! is_array($rapport['advisories'])) {
        throw new UnexpectedValueException('rapport de composer audit sans liste « advisories »');
    }

    $avis = [];
    foreach ($rapport['advisories'] as $paquet => $liste) {
        foreach ($liste as $un) {
            $identifiants = array_merge(
                [$un['advisoryId'] ?? null, $un['cve'] ?? null],
                array_column($un['sources'] ?? [], 'remoteId'),
            );
            $avis[] = [
                'outil' => 'composer',
                'paquet' => $un['packageName'] ?? (string) $paquet,
                'identifiants' => array_values(array_filter($identifiants)),
                'gravite' => $un['severity'] ?? null,
                'titre' => $un['title'] ?? '',
                'lien' => $un['link'] ?? '',
            ];
        }
    }

    return $avis;
}

function avisNpm(array $rapport): array
{
    if (($rapport['auditReportVersion'] ?? null) !== 2 || ! isset($rapport['vulnerabilities'])) {
        throw new UnexpectedValueException('rapport de npm audit illisible ou en erreur');
    }

    // Chaque avis est porté par le paquet fautif ; les paquets qui en dépendent ne font que le nommer.
    $avis = [];
    foreach ($rapport['vulnerabilities'] as $vulnerabilite) {
        foreach ($vulnerabilite['via'] ?? [] as $source) {
            if (! is_array($source)) {
                continue;
            }
            $identifiant = basename((string) ($source['url'] ?? '')) ?: 'npm-'.($source['source'] ?? '?');
            $avis[$identifiant.' '.($source['name'] ?? '?')] = [
                'outil' => 'npm',
                'paquet' => $source['name'] ?? '?',
                'identifiants' => [$identifiant],
                'gravite' => $source['severity'] ?? null,
                'titre' => $source['title'] ?? '',
                'lien' => $source['url'] ?? '',
            ];
        }
    }

    if ($rapport['vulnerabilities'] !== [] && $avis === []) {
        throw new UnexpectedValueException('npm audit signale des vulnérabilités sans aucun avis lisible');
    }

    return array_values($avis);
}

function exceptions(string $fichier): array
{
    $liste = lireJson($fichier);

    if (! array_is_list($liste)) {
        throw new UnexpectedValueException('la liste d\'exceptions doit être un tableau');
    }

    foreach ($liste as $exception) {
        $date = is_array($exception) ? ($exception['expiration'] ?? '') : '';
        if (! is_string($date) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || empty($exception['id']) || empty($exception['motif'])) {
            throw new UnexpectedValueException('exception incomplète : « id », « motif » et « expiration » (AAAA-MM-JJ) sont obligatoires');
        }
    }

    return $liste;
}

function uneLigne(string $texte): string
{
    return trim(preg_replace('/\s+/', ' ', $texte));
}

function decider(array $avis, array $exceptions, string $aujourdhui): array
{
    $bilan = ['bloquants' => [], 'admis' => [], 'exceptes' => [], 'expirees' => [], 'bientot' => []];
    $valides = [];

    foreach ($exceptions as $exception) {
        if ($exception['expiration'] < $aujourdhui) {
            $bilan['expirees'][] = $exception;

            continue;
        }
        $valides[strtolower($exception['id'])] = $exception;
        $jours = (int) (new DateTimeImmutable($aujourdhui))->diff(new DateTimeImmutable($exception['expiration']))->days;
        if ($jours <= PREAVIS_JOURS) {
            $bilan['bientot'][] = $exception + ['jours' => $jours];
        }
    }

    foreach ($avis as $un) {
        $couvert = array_intersect(array_map('strtolower', $un['identifiants']), array_keys($valides));
        $gravite = strtolower((string) $un['gravite']);

        if ($couvert !== []) {
            $bilan['exceptes'][] = $un;
        } elseif (in_array($gravite, GRAVITES_ADMISES, true)) {
            $bilan['admis'][] = $un;
        } else {
            $bilan['bloquants'][] = $un;
        }
    }

    return $bilan;
}

function decrire(array $avis): string
{
    return uneLigne(sprintf(
        '%s %s [%s] %s — %s %s',
        $avis['outil'],
        $avis['paquet'],
        $avis['gravite'] ?: 'gravité non indiquée',
        implode(', ', $avis['identifiants']),
        $avis['titre'],
        $avis['lien'],
    ));
}

$options = getopt('', ['exceptions:', 'composer:', 'npm:', 'aujourdhui:', 'rapport:']);

try {
    if (! isset($options['exceptions']) || (! isset($options['composer']) && ! isset($options['npm']))) {
        throw new UnexpectedValueException('usage : --exceptions=F avec --composer=F ou --npm=F');
    }

    $avis = array_merge(
        isset($options['composer']) ? avisComposer(lireJson($options['composer'])) : [],
        isset($options['npm']) ? avisNpm(lireJson($options['npm'])) : [],
    );
    $bilan = decider($avis, exceptions($options['exceptions']), $options['aujourdhui'] ?? gmdate('Y-m-d'));
} catch (UnexpectedValueException $erreur) {
    echo '::error::Audits non vérifiés : '.$erreur->getMessage().PHP_EOL;
    exit(2);
}

$lignes = [];
foreach ($bilan['bloquants'] as $un) {
    $lignes[] = ['error', 'Avis bloquant : '.decrire($un)];
}
foreach ($bilan['expirees'] as $une) {
    $lignes[] = ['error', uneLigne("Exception expirée le {$une['expiration']} : {$une['id']} ({$une['motif']})")];
}
foreach ($bilan['bientot'] as $une) {
    $lignes[] = ['warning', uneLigne("Exception qui expire dans {$une['jours']} jour(s), le {$une['expiration']} : {$une['id']} ({$une['motif']})")];
}
foreach ($bilan['admis'] as $un) {
    $lignes[] = ['notice', 'Avis non bloquant : '.decrire($un)];
}
foreach ($bilan['exceptes'] as $un) {
    $lignes[] = ['notice', 'Avis sous exception : '.decrire($un)];
}

foreach ($lignes as [$niveau, $texte]) {
    echo "::$niveau::$texte".PHP_EOL;
}

$resume = sprintf(
    'Audits : %d avis, %d bloquant(s), %d non bloquant(s), %d sous exception, %d exception(s) expirée(s), %d bientôt expirée(s).',
    count($avis), count($bilan['bloquants']), count($bilan['admis']), count($bilan['exceptes']), count($bilan['expirees']), count($bilan['bientot']),
);
echo $resume.PHP_EOL;

if ($chemin = getenv('GITHUB_STEP_SUMMARY')) {
    $detail = array_map(fn (array $ligne) => '- '.$ligne[1], array_filter($lignes, fn (array $ligne) => $ligne[0] !== 'notice'));
    file_put_contents($chemin, "### $resume\n\n".implode("\n", $detail)."\n", FILE_APPEND);
}

if (isset($options['rapport'])) {
    file_put_contents($options['rapport'], json_encode($bilan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
}

exit($bilan['bloquants'] === [] && $bilan['expirees'] === [] ? 0 : 1);

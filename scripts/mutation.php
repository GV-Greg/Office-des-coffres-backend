<?php

// Les classes suivies par les tests de mutation, et la lecture du journal qu'écrit Pest. Lancé par scripts/mutation.sh.
// RAPPORT SEULEMENT : le score ne fait jamais échouer. Un échec veut dire qu'il n'a pas pu être mesuré (classe
// déplacée, pilote de couverture absent, journal incomplet ou illisible).
//
// Usage : php scripts/mutation.php --classes                      la liste à mesurer, après vérification
//         php scripts/mutation.php --journal=F --sortie=DOSSIER   écrit mutation.json et le résumé
// Sortie : 0 réussi ; 2 mesure impossible.

const CLASSES = [
    'App\Services\MandateAuthority',
    'App\Support\MandateCalendar',
    'App\Support\CouncilWaiting',
    'App\Services\CustomsAccess',
    'App\Casts\EncryptedModuleData',
    'App\Services\AccountPurge',
];

const SYMBOLES = ['✓' => 'tuees', '⨯' => 'survivantes', '-' => 'non_couvertes', 't' => 'delai'];
const COMPTEURS = ['tested' => 'tuees', 'untested' => 'survivantes', 'uncovered' => 'non_couvertes', 'timeout' => 'delai', 'pending' => 'non_lancees'];

function fichierDe(string $classe): string
{
    return 'app/'.str_replace('\\', '/', substr($classe, strlen('App\\'))).'.php';
}

function score(array $compte): ?float
{
    $total = array_sum($compte);

    return $total === 0 ? null : round(100 * ($compte['tuees'] + $compte['delai']) / $total, 2);
}

/** Le rapport tiré du journal de Pest. Tout écart entre les lignes lues et le total annoncé rend le journal illisible. */
function analyser(string $journal): array
{
    $vide = array_fill_keys(array_values(COMPTEURS), 0);
    $fichiers = [];
    $restes = [];
    $courant = null;

    foreach (preg_split('/\R/', $journal) as $ligne) {
        if (preg_match('/^\s*RUN\s+(\S+\.php)\s*$/', $ligne, $m)) {
            $courant = $m[1];
            $fichiers[$courant] ??= $vide;
        } elseif ($courant !== null && preg_match('/^\s*(✓|⨯|-|t)\s+Line \d+: \S+\s*$/u', $ligne, $m)) {
            $fichiers[$courant][SYMBOLES[$m[1]]]++;
        } elseif (preg_match('/^\s*(UNTESTED|UNCOVERED)\s+(\S+)\s+>\s+Line (\d+): (\S+) - ID: (\S+)/', $ligne, $m)) {
            $restes[] = ['fichier' => $m[2], 'ligne' => (int) $m[3], 'mutateur' => $m[4], 'id' => $m[5],
                'etat' => $m[1] === 'UNTESTED' ? 'survivante' : 'non couverte'];
        }
    }

    if (! preg_match('/^\s*Mutations:\s+(.+)$/m', $journal, $m) || ! preg_match('/^\s*Score:\s+([\d.]+)\s*%/m', $journal, $s)) {
        throw new UnexpectedValueException('journal sans total ni score : la mesure n\'est pas allée à son terme');
    }

    $annonce = $vide;
    preg_match_all('/(\d+) ([a-z]+)/', $m[1], $trouves, PREG_SET_ORDER);
    foreach ($trouves as [, $nombre, $mot]) {
        $annonce[COMPTEURS[$mot] ?? throw new UnexpectedValueException("compteur inconnu : $mot")] = (int) $nombre;
    }

    $somme = $vide;
    foreach ($fichiers as $compte) {
        foreach ($compte as $cle => $nombre) {
            $somme[$cle] += $nombre;
        }
    }
    if ($somme !== $annonce) {
        throw new UnexpectedValueException('les lignes lues ne font pas le total annoncé : '.json_encode($somme).' contre '.json_encode($annonce));
    }

    foreach (CLASSES as $classe) {
        if (! isset($fichiers[fichierDe($classe)])) {
            throw new UnexpectedValueException('aucune mutation pour '.fichierDe($classe));
        }
    }

    $classes = [];
    foreach ($fichiers as $fichier => $compte) {
        $classes[] = ['fichier' => $fichier] + $compte + ['score' => score($compte)];
    }

    return ['score' => (float) $s[1], 'mutations' => $annonce, 'classes' => $classes, 'restes' => $restes];
}

function resume(array $rapport): string
{
    $lignes = [
        '## Tests de mutation (rapport seulement)', '',
        sprintf('Score : **%.2f %%** des modifications du code remarquées par un test.', $rapport['score']), '',
        '| Fichier | Score | Remarquées | Survivantes | Non couvertes | Délai dépassé |',
        '|---|---|---|---|---|---|',
    ];
    foreach ($rapport['classes'] as $c) {
        $lignes[] = sprintf('| `%s` | %.2f %% | %d | %d | %d | %d |', $c['fichier'], $c['score'], $c['tuees'], $c['survivantes'], $c['non_couvertes'], $c['delai']);
    }

    return implode("\n", $lignes)."\n\nLe détail de chaque modification restée inaperçue est dans l'artefact (`mutation.log`).\n";
}

/** La liste donnée à Pest, refusée si une classe a bougé ou si rien ne peut mesurer la couverture. */
function classesAMesurer(): string
{
    if (! extension_loaded('pcov')) {
        throw new UnexpectedValueException('pilote de couverture « pcov » absent');
    }
    foreach (CLASSES as $classe) {
        if (! is_file(dirname(__DIR__).'/'.fichierDe($classe))) {
            throw new UnexpectedValueException('classe introuvable : '.fichierDe($classe).' (liste à mettre à jour)');
        }
    }

    return implode(',', CLASSES);
}

$options = getopt('', ['classes', 'journal:', 'sortie:']);

try {
    if (isset($options['classes'])) {
        echo classesAMesurer(), "\n";
        exit(0);
    }

    $journal = $options['journal'] ?? '';
    $sortie = $options['sortie'] ?? '';
    if (! is_file($journal) || ! is_dir($sortie)) {
        throw new UnexpectedValueException('journal ou dossier de sortie absent');
    }

    $rapport = analyser(file_get_contents($journal));
    file_put_contents("$sortie/mutation.json", json_encode($rapport, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

    $texte = resume($rapport);
    echo "\n", $texte, "\nRapport : $sortie\n";
    if ($resumeDuTravail = getenv('GITHUB_STEP_SUMMARY')) {
        file_put_contents($resumeDuTravail, $texte, FILE_APPEND);
    }
} catch (UnexpectedValueException $e) {
    fwrite(STDERR, 'Mesure de mutation impossible : '.$e->getMessage()."\n");
    exit(2);
}

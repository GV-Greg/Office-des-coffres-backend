<?php

// Parité des langues du backend : toute clé de lang/fr a son pendant dans lang/en et inversement, sauf les
// écarts VOULUS ou anciens listés dans ecarts-lang.php. Hors des suites de phpunit.xml : lancé par
// controles.yml seul, il bloque la fusion et jamais le déploiement.

/** Les clés d'une langue, par fichier (« mandates », « accounts »…, et le fichier JSON s'il existe). */
function clesDeLangue(string $langue): array
{
    $dossier = dirname(__DIR__, 2).'/lang';
    $aplatir = function (array $valeurs, string $prefixe) use (&$aplatir): array {
        $cles = [];
        foreach ($valeurs as $cle => $valeur) {
            $cles = array_merge($cles, is_array($valeur) ? $aplatir($valeur, "$prefixe$cle.") : ["$prefixe$cle"]);
        }

        return $cles;
    };

    $fichiers = [];
    foreach (glob("$dossier/$langue/*.php") as $fichier) {
        $fichiers[basename($fichier, '.php')] = $aplatir(require $fichier, '');
    }

    if (is_file("$dossier/$langue.json")) {
        $fichiers['json'] = array_keys(json_decode(file_get_contents("$dossier/$langue.json"), true, flags: JSON_THROW_ON_ERROR));
    }

    return $fichiers;
}

function ecartsVoulus(): array
{
    return require __DIR__.'/ecarts-lang.php';
}

test('les fichiers de langue sont lus', function () {
    $fr = clesDeLangue('fr');
    $en = clesDeLangue('en');

    expect($fr)->toHaveKeys(['mandates', 'validation', 'json'])
        ->and($en)->toHaveKeys(['mandates', 'validation'])
        ->and(count($fr['mandates']))->toBeGreaterThan(50);
});

test('aucune clé anglaise sans son français', function () {
    $fr = clesDeLangue('fr');
    $manquantes = [];

    foreach (clesDeLangue('en') as $fichier => $cles) {
        foreach (array_diff($cles, $fr[$fichier] ?? []) as $cle) {
            $manquantes[] = "$fichier : $cle";
        }
    }

    expect($manquantes)->toBe([]);
});

test('tout fichier français a son anglais, ou figure avec son motif dans les écarts', function () {
    $listes = ecartsVoulus()['fichiers'];

    expect(array_values(array_diff(array_keys(array_diff_key(clesDeLangue('fr'), clesDeLangue('en'))), array_keys($listes))))->toBe([])
        ->and(array_filter($listes, fn (string $motif) => trim($motif) === ''))->toBe([]);
});

test('toute clé française a son anglaise, ou figure dans les écarts', function () {
    $en = clesDeLangue('en');
    $listes = ecartsVoulus()['cles'];
    $manquantes = [];

    foreach (array_intersect_key(clesDeLangue('fr'), $en) as $fichier => $cles) {
        foreach (array_diff($cles, $en[$fichier], $listes[$fichier] ?? []) as $cle) {
            $manquantes[] = "$fichier : $cle";
        }
    }

    expect($manquantes)->toBe([]);
});

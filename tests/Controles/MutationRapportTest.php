<?php

// La lecture du journal par scripts/mutation.php, sur des journaux fabriqués. Hors des suites de phpunit.xml, comme
// tout ce dossier : lancé par controles.yml.

const FICHIERS_MUTES = [
    'app/Services/MandateAuthority.php', 'app/Support/MandateCalendar.php', 'app/Support/CouncilWaiting.php',
    'app/Services/CustomsAccess.php', 'app/Casts/EncryptedModuleData.php', 'app/Services/AccountPurge.php',
];

/** Un journal à la forme de celui de Pest : une modification remarquée par fichier, plus ce que $premier ajoute. */
function journalDeMutation(array $fichiers = FICHIERS_MUTES, string $total = '1 untested, 1 uncovered, 1 timeout, 6 tested', ?string $score = '77.78'): string
{
    $texte = "  Mutating application files...\n";
    foreach ($fichiers as $rang => $fichier) {
        $texte .= "\n   RUN  $fichier\n  ✓ Line 10: IfNegated\n";
        if ($rang === 0) {
            $texte .= "  ⨯ Line 12: IncrementInteger\n  - Line 14: RemoveMethodCall\n  t Line 16: ForeachEmptyIterable\n";
        }
    }
    $texte .= "  ------------\n   UNTESTED  {$fichiers[0]}  > Line 12: IncrementInteger - ID: abc123\n\n- return 1;\n+ return 2;\n\n"
        ."   UNCOVERED  {$fichiers[0]}  > Line 14: RemoveMethodCall - ID: def456\n\n  Mutations: $total\n";

    return $score === null ? $texte : $texte."  Score:     $score%\n  Duration:  1.00s\n";
}

function lireLeJournal(string $journal): array
{
    $dossier = sys_get_temp_dir().'/odc-mutation-essai-'.bin2hex(random_bytes(6));
    mkdir($dossier);
    file_put_contents("$dossier/journal.log", $journal);

    // Le résumé du travail en cours ne doit pas recevoir les scores inventés ici.
    $environnement = array_diff_key(getenv(), array_flip(['GITHUB_STEP_SUMMARY']));
    $commande = [PHP_BINARY, dirname(__DIR__, 2).'/scripts/mutation.php', "--journal=$dossier/journal.log", "--sortie=$dossier"];
    $processus = proc_open($commande, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, null, $environnement);
    $sortie = stream_get_contents($tubes[1]).stream_get_contents($tubes[2]);
    $code = proc_close($processus);
    $rapport = is_file("$dossier/mutation.json") ? json_decode(file_get_contents("$dossier/mutation.json"), true) : null;

    array_map('unlink', glob("$dossier/*"));
    rmdir($dossier);

    return [$code, $sortie, $rapport];
}

test('un journal complet donne le score, le détail par fichier et ce qui a échappé aux tests', function () {
    [$code, $sortie, $rapport] = lireLeJournal(journalDeMutation());

    expect($code)->toBe(0)
        ->and($sortie)->toContain('Score : **77.78 %**')
        ->and($rapport['mutations'])->toBe(['tuees' => 6, 'survivantes' => 1, 'non_couvertes' => 1, 'delai' => 1, 'non_lancees' => 0])
        ->and($rapport['classes'])->toHaveCount(6)
        ->and($rapport['classes'][0]['score'])->toEqual(50)
        ->and(array_column($rapport['restes'], 'etat', 'id'))->toBe(['abc123' => 'survivante', 'def456' => 'non couverte']);
});

test('un score bas n\'est pas un échec : le rapport ne bloque rien', function () {
    [$code] = lireLeJournal(journalDeMutation(score: '3.00'));

    expect($code)->toBe(0);
});

test('une mesure inachevée ou illisible est un échec', function (string $journal, string $motif) {
    [$code, $sortie, $rapport] = lireLeJournal($journal);

    expect($code)->toBe(2)
        ->and($sortie)->toContain($motif)
        ->and($rapport)->toBeNull();
})->with([
    'sans score' => [fn () => journalDeMutation(score: null), 'pas allée à son terme'],
    'total qui ne correspond pas aux lignes' => [fn () => journalDeMutation(total: '99 tested'), 'ne font pas le total'],
    'compteur inconnu' => [fn () => journalDeMutation(total: '9 envolees'), 'compteur inconnu'],
    'une classe sans aucune mutation' => [
        fn () => journalDeMutation(array_slice(FICHIERS_MUTES, 0, 5), '1 untested, 1 uncovered, 1 timeout, 5 tested'),
        'aucune mutation pour app/Services/AccountPurge.php',
    ],
]);

test('chaque classe de la liste existe', function () {
    foreach (FICHIERS_MUTES as $fichier) {
        expect(is_file(dirname(__DIR__, 2).'/'.$fichier))->toBeTrue($fichier);
    }

    $script = file_get_contents(dirname(__DIR__, 2).'/scripts/mutation.php');
    foreach (FICHIERS_MUTES as $fichier) {
        expect($script)->toContain('App\\'.str_replace(['app/', '.php', '/'], ['', '', '\\'], $fichier));
    }
});

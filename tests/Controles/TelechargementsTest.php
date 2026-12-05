<?php

// Les nouvelles tentatives de scripts/controles.sh, avec un faux `docker` : un refus passager du registre ne
// rend pas le contrôle rouge, un refus durable le fait échouer sans qu'il soit lancé.

/** Lance le contrôle « workflows » dans un dépôt jetable ; les `$refus` premiers téléchargements échouent. */
function lancerAvecRefus(int $refus): array
{
    $dossier = sys_get_temp_dir().'/odc-images-'.bin2hex(random_bytes(6));
    mkdir("$dossier/depot/scripts", recursive: true);
    mkdir("$dossier/bin");
    copy(dirname(__DIR__, 2).'/scripts/controles.sh', "$dossier/depot/scripts/controles.sh");
    file_put_contents("$dossier/bin/docker", <<<'SH'
    #!/usr/bin/env bash
    case "$1" in
      image) exit 1 ;;
      pull) echo pull >> "$JOURNAL"
            [ "$(grep -c pull "$JOURNAL")" -gt "$REFUS" ] || { echo "401 Unauthorized" >&2; exit 1; } ;;
      run) echo run >> "$JOURNAL" ;;
    esac
    SH);
    chmod("$dossier/bin/docker", 0755);

    $git = 'git -c user.name=essai -c user.email=essai@example.test -C '.escapeshellarg("$dossier/depot");
    exec("$git init -q && $git add -A && $git commit -q --no-verify -m essai", result_code: $prepare);
    expect($prepare)->toBe(0);

    $environnement = ['PATH' => "$dossier/bin:".getenv('PATH'), 'JOURNAL' => "$dossier/journal", 'REFUS' => (string) $refus,
        'CONTROLES_ATTENTE' => '0', 'CONTROLES_SORTIE' => "$dossier/sortie"] + getenv();
    $processus = proc_open(['bash', "$dossier/depot/scripts/controles.sh", 'workflows', 'HEAD'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, null, $environnement);
    $sortie = stream_get_contents($tubes[1]).stream_get_contents($tubes[2]);
    $code = proc_close($processus);
    $journal = array_count_values(file("$dossier/journal", FILE_IGNORE_NEW_LINES));
    exec('rm -rf '.escapeshellarg($dossier));

    return [$code, $journal, $sortie];
}

test('un refus passager est suivi d\'un nouvel essai, et le contrôle tourne', function () {
    [$code, $journal] = lancerAvecRefus(2);

    expect($code)->toBe(0)->and($journal)->toBe(['pull' => 3, 'run' => 1]);
});

test('un refus durable fait échouer après cinq essais, sans lancer le contrôle', function () {
    [$code, $journal, $sortie] = lancerAvecRefus(99);

    expect($code)->toBe(4)->and($journal)->toBe(['pull' => 5])->and($sortie)->toContain('Téléchargement impossible');
});

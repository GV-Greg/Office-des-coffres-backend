<?php

// Le téléchargement des images dans scripts/controles.sh, avec un faux `docker` : miroir d'abord, repli sur Docker
// Hub, nouveaux essais. Un refus passager ne rend pas le contrôle rouge ; un refus durable le fait échouer sans
// qu'il soit lancé.

/**
 * Lance un contrôle dans un dépôt jetable. Les `$refus` premiers téléchargements échouent, et tous ceux du miroir
 * si `$miroirVide`. Le journal rend la source de chaque téléchargement et l'image réellement lancée.
 */
function lancerControle(int $refus = 0, bool $miroirVide = false, array $arguments = ['workflows', 'HEAD']): array
{
    $dossier = sys_get_temp_dir().'/odc-images-'.bin2hex(random_bytes(6));
    mkdir("$dossier/depot/scripts", recursive: true);
    mkdir("$dossier/bin");
    copy(dirname(__DIR__, 2).'/scripts/controles.sh', "$dossier/depot/scripts/controles.sh");
    file_put_contents("$dossier/bin/docker", <<<'SH'
    #!/usr/bin/env bash
    case "$1" in
      image) exit 1 ;;
      pull) echo "pull ${!#}" >> "$JOURNAL"
            if [ "$MIROIR_VIDE" = 1 ] && [[ "${!#}" == mirror.gcr.io/* ]]; then echo "manifest unknown" >&2; exit 1; fi
            [ "$(grep -c '^pull' "$JOURNAL")" -gt "$REFUS" ] || { echo "401 Unauthorized" >&2; exit 1; } ;;
      run) for argument in "$@"; do [[ "$argument" != *@sha256:* ]] || echo "run $argument" >> "$JOURNAL"; done ;;
    esac
    SH);
    chmod("$dossier/bin/docker", 0755);

    $git = 'git -c user.name=essai -c user.email=essai@example.test -C '.escapeshellarg("$dossier/depot");
    exec("$git init -q && $git add -A && $git commit -q --no-verify -m essai", result_code: $prepare);
    expect($prepare)->toBe(0);

    $environnement = ['PATH' => "$dossier/bin:".getenv('PATH'), 'JOURNAL' => "$dossier/journal", 'REFUS' => (string) $refus,
        'MIROIR_VIDE' => $miroirVide ? '1' : '0', 'CONTROLES_ATTENTE' => '0', 'CONTROLES_SORTIE' => "$dossier/sortie"] + getenv();
    $processus = proc_open(['bash', "$dossier/depot/scripts/controles.sh", ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, null, $environnement);
    $sortie = stream_get_contents($tubes[1]).stream_get_contents($tubes[2]);
    $code = proc_close($processus);
    $journal = ['pull' => [], 'run' => []];
    foreach (file("$dossier/journal", FILE_IGNORE_NEW_LINES) as $ligne) {
        [$geste, $image] = explode(' ', $ligne, 2);
        // La source seule : « miroir » ou « origine ». L'empreinte doit être celle que le script impose.
        expect($image)->toMatch('/@sha256:[0-9a-f]+$/');
        $journal[$geste][] = str_starts_with($image, 'mirror.gcr.io/') ? 'miroir' : 'origine';
    }
    exec('rm -rf '.escapeshellarg($dossier));

    return [$code, $journal, $sortie];
}

test('une image de Docker Hub est demandée au miroir, et c\'est elle qui est lancée', function () {
    [$code, $journal] = lancerControle();

    expect($code)->toBe(0)->and($journal)->toBe(['pull' => ['miroir'], 'run' => ['miroir']]);
});

test('si le miroir n\'a pas l\'image, elle vient de Docker Hub', function () {
    [$code, $journal] = lancerControle(miroirVide: true);

    expect($code)->toBe(0)->and($journal)->toBe(['pull' => ['miroir', 'origine'], 'run' => ['origine']]);
});

test('un refus passager des deux sources est suivi d\'un nouvel essai, et le contrôle tourne', function () {
    [$code, $journal] = lancerControle(refus: 3);

    expect($code)->toBe(0)->and($journal)->toBe(['pull' => ['miroir', 'origine', 'miroir', 'origine'], 'run' => ['origine']]);
});

test('un refus durable fait échouer après cinq essais, sans lancer le contrôle', function () {
    [$code, $journal, $sortie] = lancerControle(refus: 99);

    expect($code)->toBe(4)->and($journal['pull'])->toHaveCount(10)->and($journal['run'])->toBe([])
        ->and($sortie)->toContain('Téléchargement impossible');
});

test('une image d\'un autre registre n\'est pas demandée au miroir', function () {
    [, $journal] = lancerControle(arguments: ['secrets', 'HEAD', 'HEAD']);

    expect($journal)->toBe(['pull' => ['origine'], 'run' => ['origine']]);
});

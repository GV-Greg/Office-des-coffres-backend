<?php

// La fonction `probe` de scripts/probe-origin.sh (l'étape « Vérifier la redirection vers l'origine canonique » de deploy.yml
// en vivait, jusqu'au lot 4 des corrections du contrôleur : elle est dans un script que deploy.yml ET l'action « up » du
// workflow Maintenance lancent) est extraite du fichier et exécutée par bash avec un faux curl : un nouvel essai pour les
// seules erreurs RÉSEAU (curl sort en erreur, comme le « Resolving timed out » du 01/12/2026 côté frontend), jamais pour
// une réponse du serveur, bonne ou mauvaise.

function probeFunction(): string
{
    $script = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__, 3).'/scripts/probe-origin.sh'));
    preg_match('/^probe\(\) \{\n.*?\n\}$/ms', $script, $found);

    return $found[0] ?? '';
}

/** @return array{out: string, attempts: int, err: string, code: int} */
function runProbe(string $steps): array
{
    $dir = sys_get_temp_dir().'/odc-probe-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/curl', <<<'SH'
#!/bin/bash
n=$(($(cat "$FAKE_DIR/count" 2>/dev/null || echo 0) + 1)); echo "$n" > "$FAKE_DIR/count"
IFS=',' read -ra steps <<< "$FAKE_STEPS"
step="${steps[$((n - 1))]:-${steps[${#steps[@]} - 1]}}"
case "$step" in
  net) echo "curl: (28) Resolving timed out" >&2; exit 28 ;;
  *) printf '%s' "$step" ;;
esac
SH);
    chmod($dir.'/curl', 0755);

    $script = probeFunction()."\nsleep() { :; }\nSTATUS=\$(probe '%{http_code}' https://exemple.test)\necho \"résultat=\$STATUS\"";
    $process = proc_open(['bash', '-e', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
        'PATH' => $dir.':'.getenv('PATH'), 'FAKE_DIR' => $dir, 'FAKE_STEPS' => $steps,
    ]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($process);
    $attempts = (int) file_get_contents($dir.'/count');
    array_map('unlink', glob($dir.'/*'));
    rmdir($dir);

    return ['out' => trim($out), 'attempts' => $attempts, 'err' => $err, 'code' => $code];
}

test('la fonction est bien trouvée dans scripts/probe-origin.sh', function () {
    expect(probeFunction())->not->toBe('');
});

test('une erreur réseau puis une réponse : un nouvel essai, la réponse est rendue', function () {
    $r = runProbe('net,net,200');

    expect($r['out'])->toBe('résultat=200')->and($r['attempts'])->toBe(3)
        ->and(substr_count($r['err'], 'erreur réseau'))->toBe(2);
});

test('une réponse incorrecte du serveur n\'est JAMAIS rejouée', function () {
    $r = runProbe('404,200');

    expect($r['out'])->toBe('résultat=404')->and($r['attempts'])->toBe(1);
});

test('une mauvaise destination non plus', function () {
    $r = runProbe('301 https://ailleurs.test/');

    expect($r['out'])->toBe('résultat=301 https://ailleurs.test/')->and($r['attempts'])->toBe(1);
});

test('cinq erreurs réseau : abandon avec un jeton qui fait échouer la comparaison, sans interrompre le script', function () {
    $r = runProbe('net');

    expect($r['out'])->toBe('résultat=erreur-réseau')->and($r['attempts'])->toBe(5)->and($r['code'])->toBe(0);
});

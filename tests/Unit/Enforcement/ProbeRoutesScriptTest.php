<?php

// scripts/probe-routes.sh, exécuté pour de vrai avec un faux `curl` et un faux `sleep` : jamais de réseau, jamais d'attente.
//
// Ajouté le 06/12/2026 après une alerte « routes qui ne répondent pas » (trois POST publics en 503) dont la cause n'a pas pu être
// établie : la sonde ne gardait que le code. Elle garde maintenant, au journal du travail, de quoi dire si un 503 vient de
// l'application ou de l'hébergeur — sans jamais écrire ce qu'une page d'hébergeur peut contenir (en-têtes, corps, chemins du compte).

/**
 * @param  array<int, string>  $routes  lignes de scripts/probe-routes.txt
 * @param  array<string, array<int, string>>  $scenarios  chemin => une ligne « code|type|retry-after|corps » par essai (la dernière se répète)
 * @return array{out: string, code: int, github: string}
 */
function runRoutesProbe(array $routes, array $scenarios): array
{
    $dir = sys_get_temp_dir().'/odc-probe-routes-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/routes.txt', implode("\n", $routes)."\n");
    foreach ($scenarios as $path => $lines) {
        file_put_contents($dir.'/s_'.str_replace('/', '_', $path), implode("\n", $lines)."\n");
    }
    file_put_contents($dir.'/sleep', "#!/bin/bash\nexit 0\n");
    file_put_contents($dir.'/curl', <<<'SH'
#!/bin/bash
url="${@: -1}"
key="${url#*/api/v1/}"; key="${key//\//_}"
n=$(( $(cat "$FAKE_DIR/n_$key" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$FAKE_DIR/n_$key"
line=$(sed -n "${n}p" "$FAKE_DIR/s_$key"); [ -n "$line" ] || line=$(tail -n 1 "$FAKE_DIR/s_$key")
IFS='|' read -r code type retry body <<< "$line"
args=("$@"); hdr=""; out=""
for ((i = 0; i < ${#args[@]}; i++)); do
  case "${args[i]}" in -D) hdr="${args[i+1]}" ;; -o) out="${args[i+1]}" ;; esac
done
if [ -n "$hdr" ]; then
  { printf 'HTTP/1.1 %s X\r\n' "$code"
    [ -n "$type" ] && printf 'Content-Type: %s\r\n' "$type"
    [ -n "$retry" ] && printf 'Retry-After: %s\r\n' "$retry"
    printf 'Server: SERVEURSECRET/9\r\nX-Compte: compte123\r\n\r\n'; } > "$hdr"
fi
[ -n "$out" ] && printf '%s' "$body" > "$out"
printf '%s' "$code"
SH);
    chmod($dir.'/curl', 0755);
    chmod($dir.'/sleep', 0755);
    touch($dir.'/github-output');

    $process = proc_open(['bash', dirname(__DIR__, 3).'/scripts/probe-routes.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
        'PATH' => $dir.':'.getenv('PATH'),
        'FAKE_DIR' => $dir,
        'PROBE_BASE' => 'https://hote.exemple.test/api/v1',
        'PROBE_FILE' => $dir.'/routes.txt',
        'GITHUB_OUTPUT' => $dir.'/github-output',
    ]);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    $code = proc_close($process);
    $github = file_get_contents($dir.'/github-output');
    array_map('unlink', glob($dir.'/*'));
    rmdir($dir);

    return ['out' => $out, 'code' => $code, 'github' => $github];
}

test('toutes les routes répondent le code attendu : sortie 0, aucun détail de réponse', function () {
    $result = runRoutesProbe(['POST auth/forgot-password 422', 'GET map 200'], [
        'auth/forgot-password' => ['422|application/json||{}'],
        'map' => ['200|application/json||{}'],
    ]);

    expect($result['code'])->toBe(0)
        ->and($result['out'])->toContain('OK  POST auth/forgot-password → 422')->toContain('2 routes répondent le code attendu')
        ->not->toContain('réponse :')
        ->and($result['github'])->toBe('');
});

test('un 503 passager qui se rétablit laisse sa trace au journal, sans faire échouer la sonde', function () {
    $result = runRoutesProbe(['POST auth/register 422'], [
        'auth/register' => ['503|application/json|30|{"message":"maintenance"}', '422|application/json||{}'],
    ]);

    expect($result['code'])->toBe(0)
        ->and($result['out'])->toContain('essai 1 : 503 (type=application/json retry-after=30 corps=')
        ->toContain('OK  POST auth/register → 422')
        ->and($result['github'])->toBe('');
});

test('un 503 qui persiste : le type, Retry-After et le titre de la page — jamais le serveur, les autres en-têtes ni le corps', function () {
    $html = '<html><head><title>503 Service Unavailable</title></head><body>Le compte compte123 a atteint sa limite — /home/compte123/sites/odc</body></html>';
    $result = runRoutesProbe(['POST auth/register 422'], ['auth/register' => ["503|text/html; charset=UTF-8||{$html}"]]);

    expect($result['code'])->toBe(1)
        ->and($result['out'])->toContain('KO  POST auth/register → 503 (attendu 422)')
        ->toContain('réponse : type=text/html; charset=UTF-8 retry-after=aucun')
        ->toContain('extrait : 503 Service Unavailable')
        ->not->toContain('SERVEURSECRET')->not->toContain('X-Compte')->not->toContain('compte123')->not->toContain('/home/');
});

test('un 503 JSON de l\'application : le début du corps est donné, les chemins du compte masqués', function () {
    $json = '{"message":"Server Error","file":"/home/compte123/sites/odc/back/app/X.php"}';
    $result = runRoutesProbe(['POST auth/register 422'], ['auth/register' => ["503|application/json|30|{$json}"]]);

    expect($result['out'])->toContain('extrait : {"message":"Server Error","file":"/home/…"}')
        ->not->toContain('compte123');
});

test('une route neuve en 404 (route:cache pas encore lancé) : écart signalé avec son type de réponse', function () {
    $result = runRoutesProbe(['GET nouvelle-route 401'], ['nouvelle-route' => ['404|application/json||{"message":"Not Found"}']]);

    expect($result['code'])->toBe(1)
        ->and($result['out'])->toContain('KO  GET nouvelle-route → 404 (attendu 401)')
        ->toContain('réponse : type=application/json')->toContain('extrait : {"message":"Not Found"}')
        ->not->toContain('essai 1'); // un 404 n'est pas rejoué
});

test('ce qui part sur Discord (failed) ne porte que le code : aucun détail de la réponse', function () {
    $result = runRoutesProbe(['POST auth/register 422', 'GET map 200'], [
        'auth/register' => ['503|text/html||<title>503 Service Unavailable</title>'],
        'map' => ['200|application/json||{}'],
    ]);

    expect($result['github'])->toBe("failed=POST auth/register (503 au lieu de 422)\n");
});

test('un corps vide ou un type absent n\'arrête pas la sonde', function () {
    $result = runRoutesProbe(['POST auth/register 422'], ['auth/register' => ['500|||']]);

    expect($result['code'])->toBe(1)
        ->and($result['out'])->toContain('réponse : type=aucun retry-after=aucun corps=0 octets')->not->toContain('extrait');
});

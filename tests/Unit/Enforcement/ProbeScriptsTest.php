<?php

use Symfony\Component\Yaml\Yaml;

// Sondes de l'origine canonique et du CORS (scripts/probe-origin.sh, scripts/probe-cors.sh), sorties des workflows au lot 4 des
// corrections du contrôleur : deploy.yml ET l'action « up » du workflow Maintenance les lancent (un déploiement qui laisse
// l'Office fermé les saute). Les scripts tournent ici avec un FAUX curl et un faux sleep : aucun appel réseau, jamais le vrai serveur.

function runProbeScript(string $script, string $fakeCurl, array $env = []): array
{
    $dir = sys_get_temp_dir().'/odc-probes-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/curl', $fakeCurl);
    file_put_contents($dir.'/sleep', "#!/bin/bash\nexit 0\n");
    chmod($dir.'/curl', 0755);
    chmod($dir.'/sleep', 0755);

    $process = proc_open(['bash', dirname(__DIR__, 3).'/scripts/'.$script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + [
        'PATH' => $dir.':'.getenv('PATH'),
    ]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($process);
    array_map('unlink', glob($dir.'/*'));
    rmdir($dir);

    return ['out' => $out, 'err' => $err, 'code' => $code];
}

/** Faux curl de la sonde de l'origine : répond selon le format demandé (`-w`) et le mode (FAKE_MODE). */
const FAKE_CURL_ORIGIN = <<<'SH'
#!/bin/bash
fmt=""
while [ $# -gt 0 ]; do
  case "$1" in
    -w) fmt="$2"; shift 2 ;;
    -o|--max-time) shift 2 ;;
    -*) shift ;;
    *) shift ;;
  esac
done
canonical="https://odc-admin.creacube.be/login?verif=1"
case "$FAKE_MODE" in
  good)    [ "$fmt" = '%{http_code}' ] && printf '200' || printf '301 %s' "$canonical" ;;
  loop)    [ "$fmt" = '%{http_code}' ] && printf '301' || printf '301 %s' "$canonical" ;;
  elsewhere) [ "$fmt" = '%{http_code}' ] && printf '200' || printf '301 https://ailleurs.test/' ;;
  clear)   [ "$fmt" = '%{http_code}' ] && printf '200' || printf '200 ' ;;
esac
SH;

/** Faux curl de la sonde CORS : renvoie les en-têtes selon l'origine reçue (`-H "Origin: …"`) et le mode. */
const FAKE_CURL_CORS = <<<'SH'
#!/bin/bash
origin=""
while [ $# -gt 0 ]; do
  case "$1" in
    -H) origin="${2#Origin: }"; shift 2 ;;
    -o|--max-time) shift 2 ;;
    -*) shift ;;
    *) shift ;;
  esac
done
printf 'HTTP/2 %s\r\n' "$([ "$FAKE_MODE" = down ] && echo 503 || echo 200)"
case "$FAKE_MODE" in
  restricted) [ "$origin" = "https://officedescoffres.creacube.be" ] && printf 'Access-Control-Allow-Origin: %s\r\n' "$origin" ;;
  wildcard)   printf 'Access-Control-Allow-Origin: *\r\n' ;;
  echo)       printf 'Access-Control-Allow-Origin: %s\r\n' "$origin" ;;
  nobody)     ;;
esac
exit 0
SH;

test('sonde de l\'origine : les trois variantes redirigent, l\'origine canonique répond 200', function () {
    $r = runProbeScript('probe-origin.sh', FAKE_CURL_ORIGIN, ['FAKE_MODE' => 'good']);

    expect($r['code'])->toBe(0)->and($r['out'])->toContain('Les trois variantes redirigent');
});

test('sonde de l\'origine : une origine canonique qui redirige (boucle) est un échec', function () {
    $r = runProbeScript('probe-origin.sh', FAKE_CURL_ORIGIN, ['FAKE_MODE' => 'loop']);

    expect($r['code'])->toBe(1)->and($r['out'])->toContain('boucle de redirection');
});

test('sonde de l\'origine : une variante qui redirige ailleurs, ou ne redirige pas, est un échec', function () {
    foreach (['elsewhere', 'clear'] as $mode) {
        $r = runProbeScript('probe-origin.sh', FAKE_CURL_ORIGIN, ['FAKE_MODE' => $mode]);

        expect($r['code'])->toBe(1, $mode)->and($r['out'])->toContain('ne redirige pas vers');
    }
});

test('sonde CORS : l\'Office est autorisé, une origine tierce ne l\'est pas', function () {
    $r = runProbeScript('probe-cors.sh', FAKE_CURL_CORS, ['FAKE_MODE' => 'restricted']);

    expect($r['code'])->toBe(0)->and($r['out'])->toContain('CORS restreint');
});

test('sonde CORS : « * » ou l\'écho d\'une origine tierce sont des échecs', function () {
    foreach (['wildcard', 'echo'] as $mode) {
        $r = runProbeScript('probe-cors.sh', FAKE_CURL_CORS, ['FAKE_MODE' => $mode]);

        // Avec « * », l'origine de l'Office reçoit « * » : refusé dès la première comparaison ; avec l'écho, c'est la tierce.
        expect($r['code'])->toBe(1, $mode)->and($r['out'])->toContain('Access-Control-Allow-Origin');
    }
});

test('sonde CORS : une origine de l\'Office sans en-tête est un échec', function () {
    $r = runProbeScript('probe-cors.sh', FAKE_CURL_CORS, ['FAKE_MODE' => 'nobody']);

    expect($r['code'])->toBe(1);
});

test('sonde CORS : une API qui ne répond pas 200 est un échec', function () {
    $r = runProbeScript('probe-cors.sh', FAKE_CURL_CORS, ['FAKE_MODE' => 'down']);

    expect($r['code'])->toBe(1)->and($r['err'].$r['out'])->toContain('ne répond pas 200');
});

/** @return array<int, array<string, mixed>> les étapes (steps) de tous les jobs d'un workflow */
function workflowSteps(string $file): array
{
    $jobs = Yaml::parseFile(dirname(__DIR__, 3).'/.github/workflows/'.$file)['jobs'];

    return collect($jobs)->flatMap(fn (array $job) => $job['steps'] ?? [])->values()->all();
}

test('deploy.yml lance les deux sondes par leurs scripts, sauf quand l\'Office est resté fermé', function () {
    $steps = collect(workflowSteps('deploy.yml'));

    foreach (['probe-origin.sh', 'probe-cors.sh'] as $script) {
        $step = $steps->first(fn ($s) => str_contains($s['run'] ?? '', $script));
        expect($step)->not->toBeNull($script)
            ->and($step['if'])->toBe("steps.maintenance.outputs.mode != 'held'");
    }
});

test('les deux workflows alertent le salon d\'administration avec la phrase du script, pas une phrase écrite en dur', function () {
    foreach (['deploy.yml', 'maintenance.yml'] as $file) {
        $steps = collect(workflowSteps($file));
        $probe = $steps->first(fn ($s) => str_contains($s['run'] ?? '', 'probe-routes.sh'));
        $alert = $steps->first(fn ($s) => str_contains($s['with']['script'] ?? '', 'ROUTES_ADVICE'));

        // Le script écrit lui-même l'avertissement : le workflow ne le double plus d'un `::warning::` qui conseillerait route:cache à tort.
        expect($probe['run'])->not->toContain('::warning::', $file)
            ->and($alert)->not->toBeNull($file)
            ->and($alert['env']['DISCORD_ADMIN_WEBHOOK_URL'])->toBe('${{ secrets.DISCORD_ADMIN_WEBHOOK_URL }}')
            ->and($alert['env']['ROUTES_ADVICE'])->toBe('${{ steps.routes.outputs.advice }}')
            ->and($alert['env']['ROUTES_HEADLINE'])->toBe('${{ steps.routes.outputs.headline }}')
            ->and($alert['with']['script'])->toContain('process.env.ROUTES_HEADLINE')
            // Depuis GitHub, les POST ne sont pas joués (la protection de l'hébergeur les bloque).
            ->and($probe['run'])->not->toContain('--tout', $file)
            ->and($alert['with']['script'])->not->toContain('route:cache');
    }
});

test('l\'alerte de la réouverture ne part que pour l\'action « up », quand des routes sont en écart', function () {
    $alert = collect(workflowSteps('maintenance.yml'))->first(fn ($s) => str_contains($s['with']['script'] ?? '', 'ROUTES_ADVICE'));

    expect($alert['if'])->toBe("inputs.action == 'up' && steps.routes.outputs.failed != ''");
});

test('l\'action « up » du workflow Maintenance lance les trois sondes, et elle seule', function () {
    $steps = collect(workflowSteps('maintenance.yml'));

    foreach (['probe-origin.sh', 'probe-cors.sh', 'probe-routes.sh'] as $script) {
        $step = $steps->first(fn ($s) => str_contains($s['run'] ?? '', $script));
        expect($step)->not->toBeNull($script)
            ->and($step['if'])->toBe("inputs.action == 'up'");
    }
});

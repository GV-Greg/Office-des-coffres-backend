<?php

// scripts/maintenance.sh, exécuté pour de vrai avec un faux `curl` : jamais de réseau.
//
// Défaut corrigé le 01/12/2026 : un `curl` qui échouait (clé refusée, identifiants, réseau) était lu comme
// « open », code de sortie 0, par `status` ET par `up` — un `up` dont la lecture échouait annonçait « open »
// alors que l'Office restait fermé, déploiement vert, sans aucun signal.

const MAINT_KEY = 'sha256//AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

/** @return array{out: string, code: int, args: string} */
function runMaintenance(string $command, string $mode, array $env = []): array
{
    $dir = sys_get_temp_dir().'/odc-maint-'.bin2hex(random_bytes(4));
    mkdir($dir);
    // Ce que la commande `pin` de l'action d'envoi dépose : le nom du certificat vérifié, et ses intermédiaires.
    file_put_contents($dir.'/name', "machine.hebergeur.test\n");
    file_put_contents($dir.'/chain.pem', "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n");
    file_put_contents($dir.'/curl', <<<'SH'
#!/bin/bash
echo "$@" >> "$FAKE_DIR/args"
if [ "$FAKE_MODE" = fail ]; then echo "curl: (90) SSL: public key does not match pinned public key" >&2; exit 90; fi
case " $* " in *" -Q "*) touch "$FAKE_DIR/deleted"; exit 0 ;; esac
case " $* " in *" -T "*) touch "$FAKE_DIR/uploaded"; exit 0 ;; esac
case "$FAKE_MODE" in
  closed) printf 'a\r\ndown\r\nb\r\n' ;;
  open) printf 'a\r\nb\r\n' ;;
  closed-until-deleted) [ -e "$FAKE_DIR/deleted" ] && printf 'a\r\nb\r\n' || printf 'a\r\ndown\r\nb\r\n' ;;
  open-until-uploaded) [ -e "$FAKE_DIR/uploaded" ] && printf 'a\r\ndown\r\nb\r\n' || printf 'a\r\nb\r\n' ;;
esac
SH);
    chmod($dir.'/curl', 0755);

    $env = array_merge([
        'PATH' => $dir.':'.getenv('PATH'),
        'FAKE_DIR' => $dir,
        'FAKE_MODE' => $mode,
        'FTP_SERVER' => 'hote.exemple.test',
        'FTP_USERNAME' => 'compte',
        'FTP_PASSWORD' => 'secret',
        'FTP_PINNED_PUBKEY' => MAINT_KEY,
        'FTP_CERT_NAME_FILE' => $dir.'/name',
        'FTP_CERT_CHAIN_FILE' => $dir.'/chain.pem',
        'MAINTENANCE_SECRET' => 'essai-secret-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ], $env);

    $process = proc_open(['bash', dirname(__DIR__, 3).'/scripts/maintenance.sh', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    $code = proc_close($process);
    $args = file_exists($dir.'/args') ? file_get_contents($dir.'/args') : '';
    array_map('unlink', glob($dir.'/*'));
    rmdir($dir);

    return ['out' => trim($out), 'code' => $code, 'args' => $args];
}

test('status lit l\'état du serveur', function () {
    expect(runMaintenance('status', 'closed'))->toMatchArray(['out' => 'closed', 'code' => 0])
        ->and(runMaintenance('status', 'open'))->toMatchArray(['out' => 'open', 'code' => 0]);
});

test('un curl qui échoue n\'est JAMAIS lu comme « open » : état inconnu, arrêt', function (string $command) {
    $result = runMaintenance($command, 'fail');

    expect($result['code'])->not->toBe(0)
        ->and($result['out'])->toContain('état inconnu')
        ->and($result['out'])->not->toMatch('/^(open|closed)$/m');
})->with(['status', 'up']);

test('down avec un curl qui échoue s\'arrête sans annoncer « closed »', function () {
    $result = runMaintenance('down', 'fail');

    expect($result['code'])->not->toBe(0)
        ->and($result['out'])->not->toMatch('/^(open|closed)$/m');
});

test('up retire le fichier puis confirme', function () {
    $result = runMaintenance('up', 'closed-until-deleted');

    expect($result)->toMatchArray(['out' => 'open', 'code' => 0])
        ->and($result['args'])->toContain('DELE back/storage/framework/down');
});

test('down dépose le fichier puis confirme', function () {
    expect(runMaintenance('down', 'open-until-uploaded'))->toMatchArray(['out' => 'closed', 'code' => 0]);
});

test('up sans rien à retirer ne touche à rien', function () {
    $result = runMaintenance('up', 'open');

    expect($result)->toMatchArray(['out' => 'open', 'code' => 0])
        ->and($result['args'])->not->toContain('DELE');
});

test('toute connexion exige le chiffrement et la clé épinglée', function () {
    $args = runMaintenance('up', 'closed-until-deleted')['args'];

    foreach (array_filter(explode("\n", $args)) as $line) {
        expect($line)->toContain('--ssl-reqd')
            ->and($line)->toContain('--pinnedpubkey '.MAINT_KEY)
            ->and($line)->toContain('--proto =ftp');
    }
});

test('la chaîne et le nom du certificat sont vérifiés par curl : jamais --insecure, nom dans l\'URL, connexion renvoyée vers l\'adresse réelle', function () {
    $lines = array_filter(explode("\n", runMaintenance('up', 'closed-until-deleted')['args']));

    expect($lines)->not->toBeEmpty();
    foreach ($lines as $line) {
        expect($line)->not->toContain('--insecure')
            ->and($line)->not->toContain(' -k ')
            ->and($line)->toContain('--cacert ')
            ->and($line)->toContain('--connect-to machine.hebergeur.test:21:hote.exemple.test:21')
            ->and($line)->toContain('ftp://machine.hebergeur.test/')
            ->and($line)->not->toContain('ftp://hote.exemple.test');
    }
});

test('sans fichier de chaîne (aucun intermédiaire), curl garde les autorités du système mais vérifie toujours le nom', function () {
    $lines = array_filter(explode("\n", runMaintenance('status', 'open', ['FTP_CERT_CHAIN_FILE' => ''])['args']));

    foreach ($lines as $line) {
        expect($line)->not->toContain('--cacert')->and($line)->not->toContain('--insecure')
            ->and($line)->toContain('--connect-to machine.hebergeur.test:21:hote.exemple.test:21');
    }
});

test('quand le certificat porte l\'adresse de connexion, pas de --connect-to', function () {
    $lines = array_filter(explode("\n", runMaintenance('status', 'open', ['FTP_SERVER' => 'machine.hebergeur.test'])['args']));

    foreach ($lines as $line) {
        expect($line)->not->toContain('--connect-to')->and($line)->toContain('ftp://machine.hebergeur.test/');
    }
});

test('sans le nom du certificat, avec un fichier illisible ou un nom qui n\'est pas un hôte, le script refuse avant toute connexion', function () {
    $cases = [
        'absent' => ['FTP_CERT_NAME_FILE' => '', 'attendu' => 'FTP_CERT_NAME_FILE'],
        'illisible' => ['FTP_CERT_NAME_FILE' => '/inexistant/name', 'attendu' => 'illisible'],
        'chaîne illisible' => ['FTP_CERT_CHAIN_FILE' => '/inexistant/chain.pem', 'attendu' => 'chaîne'],
    ];

    foreach ($cases as $label => $case) {
        $attendu = array_pop($case);
        $result = runMaintenance('status', 'open', $case);

        expect($result['code'])->not->toBe(0, $label)->and($result['out'])->toContain($attendu)->and($result['args'])->toBe('');
    }
});

test('sans la clé épinglée, ou avec une clé mal formée, le script refuse avant toute connexion', function () {
    $missing = runMaintenance('status', 'open', ['FTP_PINNED_PUBKEY' => '']);
    $malformed = runMaintenance('status', 'open', ['FTP_PINNED_PUBKEY' => 'pas-une-cle']);

    expect($missing['code'])->not->toBe(0)->and($missing['out'])->toContain('FTP_PINNED_PUBKEY')->and($missing['args'])->toBe('')
        ->and($malformed['code'])->not->toBe(0)->and($malformed['out'])->toContain('forme attendue')->and($malformed['args'])->toBe('');
});

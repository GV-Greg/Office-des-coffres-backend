<?php

namespace App\Console\Commands;

use App\Support\MandateHeartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Efface les journaux quotidiens plus vieux que la durée de rétention (/legal/privacy §5 : 12 mois
 * maximum ; 180 jours, décision de Greg du 04/10/2026).
 *
 * Pourquoi la rotation du canal `daily` ne suffit pas (vérifié dans
 * Monolog\Handler\RotatingFileHandler::rotate(), 04/10/2026) : elle garde les N derniers FICHIERS,
 * pas les N derniers jours, et ne fait ce ménage qu'à la création d'un nouveau fichier. En
 * LOG_LEVEL=error, un fichier n'existe que les jours où une erreur survient : 180 fichiers peuvent
 * couvrir plusieurs années, et sans erreur rien n'est jamais effacé.
 *
 * La date fait foi par le NOM du fichier (laravel-AAAA-MM-JJ.log, un fichier = les lignes d'un
 * jour), dans le fuseau de l'application, celui de Monolog. La durée est lue dans
 * config/logging.php : une seule source. Tout autre fichier du dossier est ignoré.
 * Vaut pour les journaux techniques et pour le journal d'audit (audit-AAAA-MM-JJ.log).
 */
class PruneLogs extends Command
{
    protected $signature = 'logs:prune';

    protected $description = 'Supprime les journaux quotidiens plus anciens que la durée de rétention.';

    /** Les canaux quotidiens dont la durée est promise : journaux techniques et journal d'audit. */
    private const CHANNELS = ['daily', 'audit'];

    public function handle(): int
    {
        $report = [];
        $misconfigured = [];

        foreach (self::CHANNELS as $channel) {
            $path = (string) config("logging.channels.{$channel}.path");
            $days = config("logging.channels.{$channel}.days");

            // Sans durée (config en cache périmée), (int) null = 0 effacerait TOUS les journaux sauf
            // celui du jour : ce canal est laissé intact (incident accounts:purge du 04/10/2026).
            if ($path === '' || ! is_int($days) || $days <= 0) {
                $misconfigured[] = $channel;

                continue;
            }

            $report[$channel] = ['count' => $this->prune($path, $days), 'days' => $days];
        }

        // Un canal mal réglé = échec, sans heartbeat : l'alerte du tableau de bord le dira.
        if ($misconfigured !== []) {
            foreach ($misconfigured as $channel) {
                $this->error(__('logs.misconfigured', ['channel' => $channel]));
            }

            return self::FAILURE;
        }

        MandateHeartbeat::record('logs');
        // Une ligne par canal, avec SA durée : les deux ne sont pas liées.
        foreach ($report as $channel => $line) {
            $this->info(__('logs.pruned', ['channel' => $channel] + $line));
        }

        return self::SUCCESS;
    }

    private function prune(string $path, int $days): int
    {
        $base = preg_quote(pathinfo($path, PATHINFO_FILENAME), '/');
        $limit = Carbon::now()->startOfDay()->subDays($days);
        $deleted = 0;

        foreach (glob(dirname($path).'/*.log') ?: [] as $file) {
            if (! preg_match("/^{$base}-(\d{4}-\d{2}-\d{2})\.log$/", basename($file), $match)) {
                continue;
            }
            $date = Carbon::createFromFormat('!Y-m-d', $match[1]);
            if ($date->format('Y-m-d') !== $match[1]) {
                continue; // date impossible : pas un fichier de la rotation
            }
            if ($date->lessThan($limit) && @unlink($file)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}

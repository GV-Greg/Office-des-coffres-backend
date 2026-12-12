<?php

namespace App\Console\Commands;

use App\Support\MandateHeartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Efface la trace PAR DESTINATAIRE des e-mails de politique (`policy_notification_recipients`) 30 jours après la clôture
 * de l'entrée (décision de Greg, 12/12/2026 : « on n'a pas besoin de garder ce genre d'infos »). Ces lignes ne servent qu'à
 * éviter un doublon pendant un envoi et sa reprise ; 30 jours laissent largement le temps de reprendre un envoi interrompu.
 *
 * 🔴 Ne touche QUE les entrées closes, c'est-à-dire celles qui ont une ligne dans `policy_notifications` (une ligne par entrée,
 * jamais purgée, sans compte ni adresse) : c'est elle, et non la trace par destinataire, qui empêche qu'une entrée close reparte
 * (`policy:notify` la refuse, ou l'ignore avec `--day`). Une entrée jamais terminée (envoi partiel non repris) garde ses
 * lignes : la reprise en dépend, les effacer renverrait l'e-mail aux comptes déjà servis.
 *
 * La durée est une constante, pas une clé de configuration : un `config/*.php` livré par FTP reste sans effet tant que la
 * configuration n'est pas remise en cache en production (voir les pièges de prod).
 */
class PrunePolicyRecipients extends Command
{
    public const RETENTION_DAYS = 30;

    protected $signature = 'policy:prune-recipients';

    protected $description = 'Efface la trace par destinataire des e-mails de politique, 30 jours après la clôture de l\'entrée.';

    public function handle(): int
    {
        $limit = Carbon::now()->subDays(self::RETENTION_DAYS);

        $deleted = DB::table('policy_notification_recipients')
            ->whereIn('entry_id', DB::table('policy_notifications')->where('sent_at', '<', $limit)->select('entry_id'))
            ->delete();

        MandateHeartbeat::record('policy_recipients');
        $this->info("{$deleted} ligne(s) de trace supprimée(s).");

        return self::SUCCESS;
    }
}

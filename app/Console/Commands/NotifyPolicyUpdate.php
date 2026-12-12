<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\PolicyUpdated;
use App\Support\PolicyChangelog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Notifie les modifications substantielles de la politique (/legal/privacy §10 ; brief
 * politique-promesses §4). Lancée À LA MAIN par Greg — jamais planifiée, jamais déclenchée par un
 * diff : « substantielle » est une décision humaine, prise dans resources/policy/changelog.php.
 *
 * 🔴 UN SEUL EMAIL PAR JOUR (Greg, 16/10/2026) : par défaut, la commande regroupe toutes les entrées
 * substantielles non envoyées d'un jour (`--day=AAAA-MM-JJ`, aujourd'hui à Paris sans argument) dans
 * un email unique. Des identifiants en argument désignent des entrées précises (même regroupement).
 * Un second envoi le même jour est refusé sans `--again`.
 *
 * Refuse : une entrée inconnue, mal formée, non substantielle (désignée par son id), ou déjà envoyée.
 * Destinataires : les comptes à l'email VÉRIFIÉ seulement (§4.2). Un envoi groupé est irréversible :
 * la commande affiche le nombre de destinataires et demande confirmation (--force pour s'en passer).
 *
 * UNE TRACE PAR DESTINATAIRE (corrections du contrôleur, lot 4) : `policy_notification_recipients`, réservée avant l'envoi,
 * confirmée après, rendue si l'envoi échoue. Aucun compte ne reçoit deux fois ; après une interruption ou un échec, la même
 * commande relancée ne sert que les comptes non servis. `policy_notifications` (une ligne par entrée) n'est écrite qu'une fois
 * TOUS les comptes servis : un échec, même total, ne ferme donc jamais l'entrée. Limite assumée : un processus tué net entre
 * la réservation et l'envoi laisse un compte réservé sans confirmation (`sent_at` nul) ; la reprise le signale, ne le
 * renvoie pas (mieux vaut un oubli signalé qu'un doublon) et la trace de l'entrée le compte dans `failures`. Un groupe dont les
 * entrées n'ont pas été servies aux mêmes comptes (une entrée relancée seule) est refusé : on termine chaque entrée en la nommant.
 * La trace par destinataire est effacée 30 jours après la clôture de l'entrée (`policy:prune-recipients`) ; `policy_notifications`,
 * elle, reste et suffit à refuser un second envoi.
 */
class NotifyPolicyUpdate extends Command
{
    protected $signature = 'policy:notify {entries?* : identifiants des entrées du journal (sinon toutes celles du jour)} {--day= : jour AAAA-MM-JJ à notifier (défaut : aujourd\'hui, Paris)} {--force : envoyer sans demander confirmation} {--again : autoriser un second envoi le même jour}';

    protected $description = 'Envoie par email, en un seul message, les modifications substantielles de la politique de confidentialité d\'un jour.';

    public function handle(PolicyChangelog $changelog): int
    {
        $ids = (array) $this->argument('entries');
        $explicit = $ids !== [];

        if ($explicit && $this->option('day') !== null) {
            return $this->refuse(__('policy.command.ids_and_day'));
        }

        if (! $explicit) {
            $day = $this->option('day') ?? Carbon::now('Europe/Paris')->toDateString();
            if (! is_string($day) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                return $this->refuse(__('policy.command.bad_day', ['day' => (string) $this->option('day')]));
            }
            $ids = collect($changelog->all())->filter(fn ($e, $id) => ($e['date'] ?? null) === $day)->keys()->all();
            if ($ids === []) {
                return $this->refuse(__('policy.command.nothing_for_day', ['day' => $day]));
            }
        }

        $entries = [];
        foreach ($ids as $id) {
            $entry = $changelog->find($id);
            if ($entry === null) {
                return $this->refuse(__('policy.command.unknown', ['id' => $id]));
            }
            if ($problems = PolicyChangelog::problems($entry)) {
                return $this->refuse(__('policy.command.malformed', ['id' => $id, 'fields' => implode(', ', $problems)]));
            }
            $sent = DB::table('policy_notifications')->where('entry_id', $id)->first();

            if (! $entry['substantial']) {
                if ($explicit) {
                    return $this->refuse(__('policy.command.not_substantial', ['id' => $id]));
                }
                $this->line(__('policy.command.skipped_not_substantial', ['id' => $id]));

                continue;
            }
            if ($sent) {
                if ($explicit) {
                    return $this->refuse(__('policy.command.already_sent', ['id' => $id, 'date' => $sent->sent_at]));
                }
                $this->line(__('policy.command.skipped_already_sent', ['id' => $id, 'date' => $sent->sent_at]));

                continue;
            }
            $entries[$id] = $entry;
        }

        if ($entries === []) {
            return $this->refuse(__('policy.command.nothing_to_send'));
        }

        $dates = collect($entries)->pluck('date')->unique();
        if ($dates->count() > 1) {
            return $this->refuse(__('policy.command.several_days', ['days' => $dates->implode(', ')]));
        }

        $todayStart = Carbon::now('Europe/Paris')->startOfDay()->utc();
        if (! $this->option('again') && DB::table('policy_notifications')->where('sent_at', '>=', $todayStart)->exists()) {
            return $this->refuse(__('policy.command.already_today'));
        }

        $recipients = User::query()->whereNotNull('email_verified_at')->orderBy('id')->get();

        if ($recipients->isEmpty()) {
            return $this->refuse(__('policy.command.no_recipient'));
        }

        foreach ($entries as $id => $entry) {
            $this->line(__('policy.command.summary', ['id' => $id, 'date' => $entry['date'], 'summary' => $entry['summary']['fr']]));
        }
        $this->line(__('policy.command.recipients', ['count' => $recipients->count()]));

        // Une trace par destinataire (lot 4) : une relance ne sert que les comptes non servis. Les lignes d'un groupe sont écrites
        // ensemble, donc la première entrée dit où en est un compte… SAUF si une entrée a été relancée seule puis regroupée avec une
        // autre (constat du gardien-données, lot 4) : un compte servi pour A seule serait alors sauté pour B, ou servi deux fois.
        // Les entrées d'un groupe doivent donc avoir les mêmes comptes tracés ; sinon on refuse et on dit quoi lancer.
        $ids = array_keys($entries);
        $tracedByEntry = DB::table('policy_notification_recipients')->whereIn('entry_id', $ids)->get()->groupBy('entry_id');
        $tracedSets = collect($ids)->mapWithKeys(fn ($id) => [$id => $tracedByEntry->get($id, collect())->pluck('user_id')->sort()->values()->all()]);
        if ($tracedSets->unique(fn ($set) => json_encode($set))->count() > 1) {
            return $this->refuse(__('policy.command.inconsistent_group', ['ids' => implode(', ', $ids)]));
        }
        $traces = DB::table('policy_notification_recipients')->where('entry_id', $ids[0])->pluck('sent_at', 'user_id');
        $reservedBefore = $traces->filter(fn ($sentAt) => $sentAt === null)->count();
        $pending = $recipients->reject(fn (User $user) => $traces->has($user->id));
        if ($traces->isNotEmpty()) {
            $this->line(__('policy.command.resume', [
                'served' => $traces->filter()->count(),
                'reserved' => $traces->filter(fn ($sentAt) => $sentAt === null)->count(),
                'pending' => $pending->count(),
            ]));
        }

        if ($pending->isNotEmpty() && ! $this->option('force') && ! $this->confirm(__('policy.command.confirm'))) {
            $this->warn(__('policy.command.cancelled'));

            return self::FAILURE;
        }

        $list = array_values($entries);
        $failures = 0;
        $sent = 0;
        foreach ($pending as $user) {
            // Réservé AVANT l'envoi : deux lancements simultanés ou une relance après interruption ne servent jamais deux fois.
            if (DB::table('policy_notification_recipients')->insertOrIgnore(['entry_id' => $ids[0], 'user_id' => $user->id, 'sent_at' => null]) === 0) {
                continue;
            }
            foreach (array_slice($ids, 1) as $id) {
                DB::table('policy_notification_recipients')->insertOrIgnore(['entry_id' => $id, 'user_id' => $user->id, 'sent_at' => null]);
            }

            try {
                $user->notify(new PolicyUpdated($list[0], array_slice($list, 1)));
                DB::table('policy_notification_recipients')->where('user_id', $user->id)->whereIn('entry_id', $ids)->update(['sent_at' => Carbon::now()]);
                $sent++;
            } catch (Throwable $e) {
                $failures++;
                // La réservation est rendue : ce compte sera servi à la relance.
                DB::table('policy_notification_recipients')->where('user_id', $user->id)->whereIn('entry_id', $ids)->delete();
                // Id seulement, jamais l'adresse : une trace d'exploitation n'a pas à en porter.
                Log::error('policy:notify '.implode(', ', $ids)." : échec d'envoi (user id={$user->id}) — {$e->getMessage()}");
            }
        }

        if ($failures > 0) {
            // Rien n'est marqué envoyé : une entrée n'est fermée que lorsque tous les comptes sont servis.
            $this->error(__('policy.command.partial', ['sent' => $sent, 'failures' => $failures]));

            return self::FAILURE;
        }

        $now = Carbon::now();
        foreach ($ids as $id) {
            DB::table('policy_notifications')->insert([
                'entry_id' => $id,
                'recipients' => $recipients->count(),
                // Comptes « réservés sans confirmation » d'un lancement interrompu : ni renvoyés ni oubliés en silence (la trace les compte).
                'failures' => $reservedBefore,
                'sent_at' => $now,
            ]);
        }

        $this->info($pending->isEmpty() ? __('policy.command.all_served') : __('policy.command.done', ['count' => $sent]));

        return self::SUCCESS;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}

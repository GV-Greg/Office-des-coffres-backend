<?php

namespace App\Support;

use App\Models\SiteAnnouncement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Signale sur Discord le début puis la fin d'une maintenance annoncée (annonce active, « date et heure précises »).
 * Les heures PRÉVUES déclenchent, jamais un déploiement ; la visibilité du bandeau ne compte pas.
 *
 * Un message en retard de plus de GRACE_MINUTES sur son heure prévue n'est jamais envoyé : Discord en panne, annonce
 * ancienne, créée ou réactivée trop tard, cron arrêté. Le message de fin ne part que si celui de début est parti, et
 * attend la réouverture si l'Office est encore en maintenance, HOLD_HOURS au plus.
 *
 * Les journaux sont au niveau `error` : la production filtre en dessous.
 */
class MaintenanceNotifier
{
    public const GRACE_MINUTES = 30;

    public const HOLD_HOURS = 6;

    public function run(Carbon $now): void
    {
        $announcements = SiteAnnouncement::query()
            ->where('is_active', true)
            ->where('schedule_type', SiteAnnouncement::EXACT)
            ->orderBy('maintenance_starts_at')
            ->get();

        foreach ($announcements as $announcement) {
            $this->start($announcement, $now);
            $this->end($announcement->refresh(), $now);
        }
    }

    private function start(SiteAnnouncement $a, Carbon $now): void
    {
        $due = $a->maintenance_starts_at;
        if ($a->start_notified_at !== null || $due === null || $now->lt($due)) {
            return;
        }

        // « Maintenance en cours » après l'heure de fin, Office ouvert : ce serait faux.
        $over = $a->maintenance_ends_at !== null && $now->gte($a->maintenance_ends_at) && ! app()->isDownForMaintenance();
        if ($over || $now->gt($due->copy()->addMinutes(self::GRACE_MINUTES))) {
            $this->giveUp($a, 'start', 'délai dépassé');

            return;
        }

        $this->attempt($a, 'start', trans('announcements.discord.start', ['message' => $a->renderMessage('fr', $now)], 'fr'), $now);
    }

    private function end(SiteAnnouncement $a, Carbon $now): void
    {
        $due = $a->maintenance_ends_at;
        if ($a->end_notified_at !== null || $a->start_notified_at === null || $due === null || $now->lt($due)) {
            return;
        }

        $onTime = $now->lte($due->copy()->addMinutes(self::GRACE_MINUTES));
        $holdable = $now->lte($due->copy()->addHours(self::HOLD_HOURS));

        if (app()->isDownForMaintenance()) {
            if ($a->end_held_at === null && $onTime) {
                $this->mark($a, ['end_held_at' => $now]);
            } elseif ($a->end_held_at === null || ! $holdable) {
                $this->giveUp($a, 'end', 'Office toujours en maintenance');
            }

            return;
        }

        // Après une attente, les nouvelles tentatives se comptent depuis le premier essai, à la réouverture.
        $inTime = $a->end_held_at === null
            ? $onTime
            : $holdable && ($a->end_attempted_at === null || $now->lte($a->end_attempted_at->copy()->addMinutes(self::GRACE_MINUTES)));
        if (! $inTime) {
            $this->giveUp($a, 'end', 'délai dépassé');

            return;
        }

        $this->attempt($a, 'end', trans('announcements.discord.end', [], 'fr'), $now);
    }

    private function attempt(SiteAnnouncement $a, string $kind, string $content, Carbon $now): void
    {
        $first = $a->{"{$kind}_attempted_at"} === null;

        if (! DiscordTech::configured()) {
            if ($first) {
                Log::error('Annonce Discord non envoyée : variable DISCORD_TECH_WEBHOOK_URL absente.', $this->context($a, $kind));
                $this->mark($a, ["{$kind}_attempted_at" => $now]);
            }

            return;
        }

        // Le message est réservé AVANT l'envoi : deux passages simultanés ne peuvent pas l'envoyer deux fois.
        $claimed = SiteAnnouncement::query()->whereKey($a->getKey())->whereNull("{$kind}_notified_at")
            ->toBase()->update(["{$kind}_notified_at" => $now]);
        if ($claimed !== 1) {
            return;
        }

        $failure = DiscordTech::send($content);
        if ($failure === null) {
            return;
        }

        $this->mark($a, ["{$kind}_notified_at" => null, "{$kind}_attempted_at" => $a->{"{$kind}_attempted_at"} ?? $now]);
        if ($first) {
            Log::error('Annonce Discord : envoi échoué, nouvel essai au prochain passage.', $this->context($a, $kind) + ['cause' => $failure]);
        }
    }

    /** Abandon d'un message qui avait été essayé ou retenu ; un message jamais dû à temps s'ignore sans bruit. */
    private function giveUp(SiteAnnouncement $a, string $kind, string $reason): void
    {
        $held = $kind === 'end' && $a->end_held_at !== null;
        if ($a->{"{$kind}_attempted_at"} === null && ! $held) {
            return;
        }

        if (DiscordTech::configured()) {
            Log::error('Annonce Discord abandonnée.', $this->context($a, $kind) + ['cause' => $reason]);
        }
        $this->mark($a, ["{$kind}_attempted_at" => null] + ($kind === 'end' ? ['end_held_at' => null] : []));
    }

    /** @param array<string, ?Carbon> $values */
    private function mark(SiteAnnouncement $a, array $values): void
    {
        // Hors Eloquent : le suivi des envois ne change pas la date de modification de l'annonce.
        SiteAnnouncement::query()->whereKey($a->getKey())->toBase()->update($values);
    }

    /** @return array<string, int|string> */
    private function context(SiteAnnouncement $a, string $kind): array
    {
        return ['annonce' => $a->getKey(), 'message' => $kind === 'start' ? 'début' : 'fin'];
    }
}

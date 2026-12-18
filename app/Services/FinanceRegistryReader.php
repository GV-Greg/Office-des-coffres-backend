<?php

namespace App\Services;

use App\Models\Character;
use App\Models\CouncilMandate;
use App\Models\FinanceReport;
use App\Support\MandateCalendar;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Lecture du Registre financier (lot 2, échange module-finances `45` et `46`). Le serveur sert les FAITS : les jours inscrits, les
 * dates du mandat du lecteur, les naissances et les prix de la nourriture ; les bilans de période, les jours sans inscription et la
 * courbe se calculent côté site. FinanceRegister reste le seul écrivain.
 *
 * Règles portées ici :
 *  - lecteurs : le bailli et le dirigeant en fonction voient tous les jours inscrits de la province, depuis toujours (Greg, `46` Q1) ;
 *    un ancien titulaire, la période de son mandat seulement, de son entrée en fonction au jour où il a pris fin (exclu) ;
 *  - jamais un auteur : aucun lecteur n'apprend qui a inscrit un bilan (lot 1, Q2) ; seuls les bilans en place sont servis ;
 *  - légèreté : chaque jour est servi en RÉSUMÉ (trésorerie, totaux) ; le DÉTAIL des comptes ne l'est qu'à partir de la veille de
 *    l'entrée en fonction du lecteur (`detail_from`). Un jour plus ancien se lit par `day()`, un à la fois.
 */
class FinanceRegistryReader
{
    public const MID_DAYS = MineRegistryReader::MID_DAYS;

    public const END_DAYS = MineRegistryReader::END_DAYS;

    public function __construct(
        private readonly MandateAuthority $authority,
        private readonly LivestockRegister $livestock,
        private readonly FeedPrices $feedPrices,
    ) {}

    /** @return array<string, mixed>|null null : le personnage ne consulte pas le registre maintenant */
    public function readFor(Character $character): ?array
    {
        $mandate = $this->authority->financeReaderMandate($character);

        return $mandate ? $this->read($mandate, past: false) : null;
    }

    /**
     * Un mandat PASSÉ du personnage, en lecture seule, fenêtré. Un mandat d'un autre, révoqué ou sans poste de lecture : null.
     *
     * @return array<string, mixed>|null
     */
    public function readForPastMandate(Character $character, int $mandateId): ?array
    {
        $mandate = $this->authority->pastFinanceReaderMandates($character)->firstWhere('id', $mandateId);

        return $mandate instanceof CouncilMandate ? $this->read($mandate, past: true) : null;
    }

    /**
     * Un jour du registre, en entier, pour le lecteur EN FONCTION (les jours d'avant `detail_from`) : le bilan, la veille, les
     * naissances du jour et les prix qui les valorisent. null : pas lecteur. Un jour à venir est refusé par le contrôleur.
     *
     * @return array<string, mixed>|null
     */
    public function day(Character $character, string $day): ?array
    {
        $mandate = $this->authority->financeReaderMandate($character);
        if (! $mandate) {
            return null;
        }
        $provinceId = $mandate->province_id;
        $previousDay = MandateCalendar::shiftGameDay($day, -1);
        $report = $this->active($provinceId, $day, $day)->first();
        $previous = $this->active($provinceId, $previousDay, $previousDay)->first();

        return [
            'day' => $day,
            'report' => $report ? $this->present($report) : null,
            'previous' => $previous ? ['day' => $previousDay, 'report' => $this->present($previous)] : null,
            'births' => $this->livestock->births($provinceId, $day, $day),
            'prices' => $this->feedPrices->all($mandate->province, to: $day),
        ];
    }

    /** @return array<string, mixed> */
    private function read(CouncilMandate $mandate, bool $past): array
    {
        // Un mandat lecteur est toujours entré en fonction, et un mandat passé a toujours pris fin (dates converties par le
        // modèle parent, que l'analyse statique ne suit pas : parse() accepte les deux formes).
        $inOffice = Carbon::parse($mandate->in_office_from);
        $start = MandateCalendar::gameDayOf($inOffice);
        // Mandat passé : du premier jour au dernier, le jour où il a pris fin exclu (celui du successeur).
        $ended = $past ? MandateCalendar::gameDayOf(Carbon::parse($mandate->holds_until)) : null;
        $from = $past ? $start : null;
        $to = $past ? MandateCalendar::shiftGameDay($ended, -1) : MandateCalendar::today();
        // Détail des comptes : le mandat, et sa veille pour l'écart du premier jour (jamais hors de la fenêtre d'un mandat passé).
        $detailFrom = $past ? $start : MandateCalendar::shiftGameDay($start, -1);

        $reports = $this->active($mandate->province_id, $from, $to)->get();

        return [
            'province' => ['id' => $mandate->province_id, 'name' => $mandate->province->province_name],
            'today' => MandateCalendar::today(),
            'read_only' => $past,
            'mandate' => [
                'id' => $mandate->id,
                'in_office_from' => $start,
                'mid_at' => MandateCalendar::addGameDays($inOffice, self::MID_DAYS)->toDateString(),
                'end_at' => MandateCalendar::addGameDays($inOffice, self::END_DAYS)->toDateString(),
                'ended_at' => $ended,
            ],
            'detail_from' => $detailFrom,
            'days' => $reports->map(fn (FinanceReport $r) => $this->summary($r))->values()->all(),
            'reports' => $reports
                ->filter(fn (FinanceReport $r) => $r->reported_on->toDateString() >= $detailFrom)
                ->map(fn (FinanceReport $r) => ['day' => $r->reported_on->toDateString(), 'report' => $this->present($r)])
                ->values()->all(),
            'births' => $this->livestock->births($mandate->province_id, $detailFrom, $to),
            'prices' => $this->feedPrices->all($mandate->province, to: $to),
        ];
    }

    /**
     * Les bilans EN PLACE de la province entre deux jours inclus (bornes facultatives), le plus récent d'abord.
     *
     * @return Builder<FinanceReport>
     */
    private function active(int $provinceId, ?string $from, ?string $to)
    {
        return FinanceReport::query()
            ->where('province_id', $provinceId)
            ->where('active', true)
            ->when($from, fn ($query) => $query->whereDate('reported_on', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('reported_on', '<=', $to))
            ->orderByDesc('reported_on');
    }

    /** @return array{day: string, treasury: int|null, totals: array<string, int>} */
    private function summary(FinanceReport $report): array
    {
        $payload = $report->payload;

        return [
            'day' => $report->reported_on->toDateString(),
            'treasury' => $payload['treasury'] ?? null,
            'totals' => Collection::make($payload['sections'])->map(fn (array $section) => $section['total'])->all(),
        ];
    }

    /** @return array<string, mixed> le contenu servi, sans la version du lecteur */
    private function present(FinanceReport $report): array
    {
        $payload = $report->payload;
        unset($payload['parser']);

        return $payload;
    }
}

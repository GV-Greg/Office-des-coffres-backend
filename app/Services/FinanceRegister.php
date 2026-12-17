<?php

namespace App\Services;

use App\Exceptions\MandateRefusal;
use App\Models\Character;
use App\Models\CouncilMandate;
use App\Models\FinanceReport;
use App\Support\FinanceReportDocument;
use App\Support\MandateCalendar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * SEUL écrivain du Registre financier. L'autorisation vient de MandateAuthority (bailli, province du poste) ; le contrôleur ne
 * valide que la forme (FinanceReportDocument).
 *
 * Règles (échange module-finances `27` à `31`) :
 * - un bilan s'inscrit pour un jour du mandat, jusqu'à aujourd'hui, attente du successeur comprise (Q1) ;
 * - même contenu qu'en place : rien n'est créé (Q3) ;
 * - autre contenu : remplacement après confirmation ; l'ancien reste en base (`active` NULL), jamais montré (Q4) ;
 * - aucun lecteur n'apprend qui a inscrit un bilan ; le bailli apprend seulement si c'est lui (Q2).
 */
class FinanceRegister
{
    public const CREATED = 'created';

    public const REPLACED = 'replaced';

    public const UNCHANGED = 'unchanged';

    public function __construct(
        private readonly LivestockRegister $livestock,
        private readonly FeedPrices $feedPrices,
    ) {}

    /** Premier jour que le bailli peut inscrire : son entrée en fonction. */
    public function firstDay(CouncilMandate $mandate): string
    {
        // financeWriterMandate() ne rend qu'un mandat en fonction (`in_office_from` jamais NULL).
        $from = $mandate->in_office_from ?? throw new LogicException('Mandat sans entrée en fonction.');

        return MandateCalendar::gameDayOf(Carbon::parse($from));
    }

    /** @throws MandateRefusal */
    public function assertWithinTerm(CouncilMandate $mandate, string $day): void
    {
        if ($day > MandateCalendar::today() || $day < $this->firstDay($mandate)) {
            throw MandateRefusal::make('reported_on', 'finance.api.finance_outside_term');
        }
    }

    /**
     * @param  array<string, mixed>  $report  déjà validé par FinanceReportDocument
     * @return array{status: string, report: FinanceReport}
     *
     * @throws MandateRefusal hors du mandat
     * @throws FinanceReplacementNeedsConfirmation un autre bilan est en place et `$confirmReplace` est faux
     */
    public function record(Character $actor, CouncilMandate $mandate, string $day, array $report, bool $confirmReplace): array
    {
        $this->assertWithinTerm($mandate, $day);

        return DB::transaction(function () use ($actor, $mandate, $day, $report, $confirmReplace) {
            $existing = $this->active($mandate->province_id, $day, lock: true);

            if ($existing && FinanceReportDocument::same($existing->payload, $report)) {
                return ['status' => self::UNCHANGED, 'report' => $existing];
            }
            if ($existing && ! $confirmReplace) {
                throw new FinanceReplacementNeedsConfirmation($existing);
            }
            $existing?->update(['active' => null]);

            $created = FinanceReport::create([
                'province_id' => $mandate->province_id,
                'reported_on' => $day,
                'character_id' => $actor->id,
                'payload' => $report,
            ]);

            $existing?->update(['replaced_by_id' => $created->id, 'replaced_at' => Carbon::now()]);

            return ['status' => $existing ? self::REPLACED : self::CREATED, 'report' => $created];
        });
    }

    /**
     * Ce que le bailli voit autour d'un jour de son mandat : l'inscription en place (date et heure, et si c'est la sienne), la
     * veille inscrite, les naissances du jour et les prix de la nourriture qui les valorisent. Jamais un auteur.
     *
     * @return array<string, mixed>
     *
     * @throws MandateRefusal hors du mandat
     */
    public function dayContext(Character $actor, CouncilMandate $mandate, string $day): array
    {
        $this->assertWithinTerm($mandate, $day);

        $existing = $this->active($mandate->province_id, $day);
        $previousDay = MandateCalendar::shiftGameDay($day, -1);
        $previous = $this->active($mandate->province_id, $previousDay);

        return [
            'day' => $day,
            'recorded' => $existing ? $this->stamp($actor, $existing) : null,
            'previous' => $previous ? ['day' => $previousDay, 'report' => $this->present($previous)] : null,
            'births' => $this->livestock->births($mandate->province_id, $day, $day),
            'prices' => $this->feedPrices->all($mandate->province, to: $day),
        ];
    }

    /**
     * Date et heure d'une inscription, et si elle est de ce personnage. Jamais son nom.
     *
     * @return array{at: string|null, by_me: bool}
     */
    public function stamp(Character $actor, FinanceReport $report): array
    {
        return [
            'at' => $report->created_at->toIso8601String(),
            'by_me' => $report->character_id === $actor->id,
        ];
    }

    /** @return array<string, mixed> le contenu servi, sans la version du lecteur */
    private function present(FinanceReport $report): array
    {
        $payload = $report->payload;
        unset($payload['parser']);

        return $payload;
    }

    private function active(int $provinceId, string $day, bool $lock = false): ?FinanceReport
    {
        return FinanceReport::query()
            ->where('province_id', $provinceId)
            ->whereDate('reported_on', $day)
            ->where('active', true)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }
}

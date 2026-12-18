<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Character;
use App\Models\CouncilMandate;
use App\Services\FinanceRegister;
use App\Services\FinanceRegistryReader;
use App\Services\FinanceReplacementNeedsConfirmation;
use App\Services\MandateAuthority;
use App\Support\FinanceReportDocument;
use App\Support\MandateApiErrors;
use App\Support\MandateCalendar;
use App\Support\MandateLabels;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Registre financier : inscription (lot 1, bailli) et lecture (lot 2, bailli et dirigeant, anciens titulaires pour leur mandat). Tout passe par un PERSONNAGE du compte : la province vient de son poste de bailli,
 * jamais de la requête. Ne valide que la forme ; les règles vivent dans MandateAuthority, FinanceRegister et
 * FinanceReportDocument. Le texte collé n'arrive jamais ici.
 */
class FinanceController extends Controller
{
    public function __construct(
        private readonly MandateAuthority $authority,
        private readonly FinanceRegister $register,
        private readonly FinanceRegistryReader $reader,
    ) {}

    /** Ce que le personnage peut faire maintenant. `province` null : il n'est pas bailli. */
    public function show(Request $request, int $character): JsonResponse
    {
        $character = $this->own($request, $character);
        if (! $character) {
            return $this->unknownCharacter();
        }

        $writer = $this->authority->financeWriterMandate($character);
        $reader = $this->authority->financeReaderMandate($character);

        return response()->json([
            'success' => true,
            'province' => $writer ? ['id' => $writer->province_id, 'name' => $writer->province->province_name] : null,
            'can_record' => $writer !== null,
            'today' => MandateCalendar::today(),
            'first_day' => $writer ? $this->register->firstDay($writer) : null,
            // Lecture du Registre (lot 2) : la province lue maintenant, et les mandats passés relus. L'écran n'en recalcule aucune règle.
            'read' => $reader ? ['id' => $reader->province_id, 'name' => $reader->province->province_name] : null,
            'past_mandates' => $this->authority->pastFinanceReaderMandates($character)->map(function (CouncilMandate $mandate) {
                $office = $this->authority->lastFinanceReaderOffice($mandate);

                return [
                    'id' => $mandate->id,
                    'province' => ['id' => $mandate->province_id, 'name' => $mandate->province?->province_name],
                    'office_key' => $office?->key,
                    'office_label' => ['fr' => MandateLabels::office($office?->key, 'fr'), 'en' => MandateLabels::office($office?->key, 'en')],
                    // Un mandat passé a toujours ses deux dates (parse() : voir FinanceRegistryReader::read).
                    'in_office_from' => MandateCalendar::gameDayOf(Carbon::parse($mandate->in_office_from)),
                    'holds_until' => MandateCalendar::gameDayOf(Carbon::parse($mandate->holds_until)),
                ];
            })->values()->all(),
        ]);
    }

    /** Le Registre financier du mandat en cours : bailli et dirigeant de la province, lecture. */
    public function registry(Request $request, int $character): JsonResponse
    {
        $character = $this->own($request, $character);
        if (! $character) {
            return $this->unknownCharacter();
        }
        $registry = $this->reader->readFor($character);

        return $registry === null
            ? MandateApiErrors::error(403, 'finance.api.finance_not_reader')
            : response()->json(['success' => true] + $registry);
    }

    /** Un jour du registre, en entier (jours d'avant le mandat du lecteur). */
    public function registryDay(Request $request, int $character, string $date): JsonResponse
    {
        $character = $this->own($request, $character);
        if (! $character) {
            return $this->unknownCharacter();
        }
        if (! $this->isDay($date)) {
            return MandateApiErrors::error(422, 'finance.api.finance_outside_term');
        }
        // Le droit d'abord (rien n'est dit à qui ne lit pas), puis le jour : un jour à venir n'a rien à lire.
        if (! $this->authority->financeReaderMandate($character)) {
            return MandateApiErrors::error(403, 'finance.api.finance_not_reader');
        }
        if ($date > MandateCalendar::today()) {
            return MandateApiErrors::error(422, 'finance.api.finance_outside_term');
        }
        $day = $this->reader->day($character, $date);

        return $day === null
            ? MandateApiErrors::error(403, 'finance.api.finance_not_reader')
            : response()->json(['success' => true] + $day);
    }

    /** Un mandat PASSÉ, lecture seule. Mandat d'un autre, révoqué ou sans droit : 403, jamais 404. */
    public function mandate(Request $request, int $character, int $mandate): JsonResponse
    {
        $character = $this->own($request, $character);
        if (! $character) {
            return $this->unknownCharacter();
        }
        $registry = $this->reader->readForPastMandate($character, $mandate);

        return $registry === null
            ? MandateApiErrors::error(403, 'finance.api.finance_not_reader')
            : response()->json(['success' => true] + $registry);
    }

    /** Contexte d'un jour du mandat (inscription en place, veille, naissances) : au bailli seul au lot 1 (Q6). */
    public function day(Request $request, int $character, string $date): JsonResponse
    {
        $character = $this->own($request, $character);
        if (! $character) {
            return $this->unknownCharacter();
        }
        $writer = $this->authority->financeWriterMandate($character);
        if (! $writer) {
            return MandateApiErrors::error(403, 'finance.api.finance_not_recorder');
        }
        if (! $this->isDay($date)) {
            return MandateApiErrors::error(422, 'finance.api.finance_outside_term');
        }

        return response()->json(['success' => true] + $this->register->dayContext($character, $writer, $date));
    }

    public function store(Request $request, int $character): JsonResponse
    {
        $character = $this->own($request, $character);
        if (! $character) {
            return $this->unknownCharacter();
        }
        $writer = $this->authority->financeWriterMandate($character);
        if (! $writer) {
            return MandateApiErrors::error(403, 'finance.api.finance_not_recorder');
        }

        $data = $request->validate([
            'reported_on' => ['required', 'date_format:Y-m-d'],
            'report' => ['required', 'array'],
            'confirm_replace' => ['sometimes', 'boolean'],
        ]);
        $report = FinanceReportDocument::validate($request->input('report'));

        try {
            ['status' => $status, 'report' => $model] = $this->register->record(
                $character, $writer, $data['reported_on'], $report, (bool) ($data['confirm_replace'] ?? false),
            );
        } catch (FinanceReplacementNeedsConfirmation $pending) {
            $response = MandateApiErrors::error(409, 'finance.api.finance_needs_confirmation', [
                'date' => $pending->existing->reported_on->format('d/m/Y'),
            ]);

            return response()->json($response->getData(true) + ['existing' => $this->register->stamp($character, $pending->existing)], 409);
        }

        return response()->json([
            'success' => true,
            'status' => $status,
            'report' => [
                'reported_on' => $model->reported_on->toDateString(),
                'province' => $writer->province->province_name,
            ],
        ], $status === FinanceRegister::UNCHANGED ? 200 : 201);
    }

    /** Un vrai jour du calendrier, au format AAAA-MM-JJ. */
    private function isDay(string $date): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    private function own(Request $request, int $character): ?Character
    {
        return $request->user()->characters()->find($character);
    }

    private function unknownCharacter(): JsonResponse
    {
        return MandateApiErrors::error(404, 'mandates.api.character_not_found');
    }
}

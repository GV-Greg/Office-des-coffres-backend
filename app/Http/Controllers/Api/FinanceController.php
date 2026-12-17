<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Character;
use App\Services\FinanceRegister;
use App\Services\FinanceReplacementNeedsConfirmation;
use App\Services\MandateAuthority;
use App\Support\FinanceReportDocument;
use App\Support\MandateApiErrors;
use App\Support\MandateCalendar;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Registre financier, lot 1 (inscription). Tout passe par un PERSONNAGE du compte : la province vient de son poste de bailli,
 * jamais de la requête. Ne valide que la forme ; les règles vivent dans MandateAuthority, FinanceRegister et
 * FinanceReportDocument. Le texte collé n'arrive jamais ici.
 */
class FinanceController extends Controller
{
    public function __construct(
        private readonly MandateAuthority $authority,
        private readonly FinanceRegister $register,
    ) {}

    /** Ce que le personnage peut faire maintenant. `province` null : il n'est pas bailli. */
    public function show(Request $request, int $character): JsonResponse
    {
        $character = $this->own($request, $character);
        if (! $character) {
            return $this->unknownCharacter();
        }

        $writer = $this->authority->financeWriterMandate($character);

        return response()->json([
            'success' => true,
            'province' => $writer ? ['id' => $writer->province_id, 'name' => $writer->province->province_name] : null,
            'can_record' => $writer !== null,
            'today' => MandateCalendar::today(),
            'first_day' => $writer ? $this->register->firstDay($writer) : null,
        ]);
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

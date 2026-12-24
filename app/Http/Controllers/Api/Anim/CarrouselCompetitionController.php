<?php

namespace App\Http\Controllers\Api\Anim;

use App\Http\Controllers\Controller;
use App\Models\AnimCarrouselCompetition;
use App\Services\CarrouselCompetitionReader;
use App\Services\CarrouselCompetitions;
use App\Support\AnimApiErrors;
use App\Support\AnimSlug;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Le Carrousel — API des compétitions : gestes du Tenant (`auth:api`, un personnage du compte) et lecture publique par l'adresse.
 * Ne valide que la FORME : toute règle (propriété, interrupteur, adresse, lieu, état) vit dans App\Services\CarrouselCompetitions.
 * Aucun mode sans compte. ⚠️ Routes ajoutées : route:cache en prod.
 */
class CarrouselCompetitionController extends Controller
{
    public function __construct(
        private readonly CarrouselCompetitions $competitions,
        private readonly CarrouselCompetitionReader $reader,
    ) {}

    /** Aperçu, validité et disponibilité de l'adresse : la seule source des règles est AnimSlug. */
    public function slug(Request $request): JsonResponse
    {
        $request->validate([
            'name' => ['nullable', 'string', 'max:190'],
            'slug' => ['nullable', 'string', 'max:60'],
        ]);

        $proposal = AnimSlug::propose((string) $request->query('name', ''));
        $candidate = $request->query('slug') !== null ? (string) $request->query('slug') : $proposal;
        $valid = AnimSlug::isValid($candidate);

        return response()->json([
            'success' => true,
            'proposal' => $proposal,
            'slug' => $candidate,
            'valid' => $valid,
            'taken' => $valid && AnimSlug::taken($candidate, AnimCarrouselCompetition::class),
            'min' => AnimSlug::MIN,
            'max' => AnimSlug::MAX,
        ]);
    }

    /** Les types d'épreuve proposés dans « Ajouter une épreuve ». */
    public function eventTypes(): JsonResponse
    {
        return response()->json(['success' => true, 'types' => $this->competitions->eventTypes()]);
    }

    /** Page partagée par l'ADRESSE, lecture seule, sans compte : visible dès la création, ouverte ou close. */
    public function show(string $slug): JsonResponse
    {
        $competition = AnimCarrouselCompetition::where('slug', $slug)->first();
        if (! $competition) {
            return AnimApiErrors::error(404, 'anim.api.competition_not_found');
        }

        return response()->json(['success' => true, 'competition' => $this->reader->read($competition)]);
    }

    /** Les compétitions de ce personnage, les plus récentes d'abord. */
    public function index(Request $request, int $character): JsonResponse
    {
        $character = $request->user()->characters()->find($character);
        if (! $character) {
            return AnimApiErrors::error(404, 'anim.api.character_not_found');
        }

        $competitions = AnimCarrouselCompetition::where('character_id', $character->id)->orderByDesc('id')->get()
            ->map(fn (AnimCarrouselCompetition $c) => $this->reader->read($c))->all();

        return response()->json(['success' => true, 'competitions' => $competitions]);
    }

    public function store(Request $request, int $character): JsonResponse
    {
        $character = $request->user()->characters()->find($character);
        if (! $character) {
            return AnimApiErrors::error(404, 'anim.api.character_not_found');
        }

        $data = $request->validate([
            'slug' => ['required', 'string', 'max:60'],
            'name' => ['required', 'string', 'min:3', 'max:190'],
        ] + self::PLACE_AND_SETTING);

        $competition = $this->competitions->create($character, $data);

        return response()->json(['success' => true, 'competition' => $this->reader->read($competition)], 201);
    }

    /** Nom, lieu, décor. L'adresse ne change plus après la création : la recevoir est une erreur de forme. */
    public function update(Request $request, int $competition): JsonResponse
    {
        return $this->manage($request, $competition, function ($host, $model) use ($request) {
            $data = $request->validate([
                'slug' => ['prohibited'],
                'name' => ['sometimes', 'required', 'string', 'min:3', 'max:190'],
            ] + self::PLACE_AND_SETTING);

            $this->competitions->update($host, $model, $data);
        });
    }

    public function close(Request $request, int $competition): JsonResponse
    {
        return $this->manage($request, $competition, fn ($host, $model) => $this->competitions->close($host, $model));
    }

    public function reopen(Request $request, int $competition): JsonResponse
    {
        return $this->manage($request, $competition, fn ($host, $model) => $this->competitions->reopen($host, $model));
    }

    public function destroy(Request $request, int $competition): JsonResponse
    {
        $model = AnimCarrouselCompetition::find($competition);
        if (! $model) {
            return AnimApiErrors::error(404, 'anim.api.competition_not_found');
        }
        $this->competitions->delete($this->competitions->ownerOf($request->user(), $model), $model);

        return response()->json(['success' => true]);
    }

    /** Forme du lieu et du décor, commune à la création et à la modification. */
    private const PLACE_AND_SETTING = [
        'kingdom_id' => ['nullable', 'integer', 'exists:rk_kingdoms,id'],
        'province_id' => ['nullable', 'integer', 'exists:rk_provinces,id'],
        'city_id' => ['nullable', 'integer', 'exists:rk_cities,id'],
        'setting' => ['nullable', 'string', 'max:'.AnimCarrouselCompetition::SETTING_MAX],
    ];

    /** Un geste du Tenant : retrouve la compétition et son propriétaire sur ce compte, applique, renvoie l'état. */
    private function manage(Request $request, int $id, callable $gesture): JsonResponse
    {
        $competition = AnimCarrouselCompetition::find($id);
        if (! $competition) {
            return AnimApiErrors::error(404, 'anim.api.competition_not_found');
        }
        $gesture($this->competitions->ownerOf($request->user(), $competition), $competition);

        return response()->json(['success' => true, 'competition' => $this->reader->read($competition->refresh())]);
    }
}

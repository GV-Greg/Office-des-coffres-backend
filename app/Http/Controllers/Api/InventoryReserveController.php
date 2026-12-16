<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\InventoryAccessDenied;
use App\Exceptions\InventoryReserveConflict;
use App\Exceptions\InventoryReserveNotFound;
use App\Http\Controllers\Controller;
use App\Models\Character;
use App\Services\InventoryReserves;
use App\Support\MandateApiErrors;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Réserves du Bilan des stocks, aux trois niveaux. Le contrôleur ne valide que la version et l'état : droits, forme et bornes vivent dans
 * App\Services\InventoryReserves. Aucune route de suppression : une réserve se désactive. Toute réponse porte la liste entière du niveau.
 * Erreurs au contrat de MandateApiErrors (code + messages {fr, en}). ⚠️ Routes ajoutées : route:cache en prod.
 */
class InventoryReserveController extends Controller
{
    public function __construct(private readonly InventoryReserves $reserves) {}

    public function index(Request $request, int $character, string $level): JsonResponse
    {
        return $this->withCharacter($request, $character, fn (Character $c) => response()->json(['success' => true] + $this->reserves->show($c, $level)));
    }

    public function store(Request $request, int $character, string $level): JsonResponse
    {
        return $this->withCharacter($request, $character, fn (Character $c) => response()->json(
            ['success' => true] + $this->reserves->create($c, $level, $request->input('name'), $request->input('items')),
            201,
        ));
    }

    public function update(Request $request, int $character, string $level, int $reserve): JsonResponse
    {
        $input = $request->validate(['active' => ['required', 'boolean'], 'version' => ['required', 'integer', 'min:1']]);

        return $this->withCharacter($request, $character, fn (Character $c) => response()->json(
            ['success' => true] + $this->reserves->update($c, $level, $reserve, $request->input('name'), $request->input('items'), (bool) $input['active'], (int) $input['version']),
        ));
    }

    /** Le personnage est celui du COMPTE (404 sinon), puis les refus propres aux réserves deviennent des réponses. */
    private function withCharacter(Request $request, int $character, Closure $then): JsonResponse
    {
        $model = $request->user()->characters()->find($character);
        if (! $model) {
            return MandateApiErrors::error(404, 'mandates.api.character_not_found');
        }

        try {
            return $then($model);
        } catch (InventoryAccessDenied $denied) {
            return MandateApiErrors::error(403, $denied->key);
        } catch (InventoryReserveNotFound) {
            return MandateApiErrors::error(404, 'inventory.api.reserve_not_found');
        } catch (InventoryReserveConflict $conflict) {
            $response = MandateApiErrors::error(409, 'inventory.api.reserve_version_conflict');

            return response()->json($response->getData(true) + ['current' => $conflict->current], 409);
        }
    }
}

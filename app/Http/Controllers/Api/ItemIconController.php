<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ItemIcon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Référentiel des icônes d'items.
 * Les routes admin (index/store/update/destroy) exigent role:admin dans api.php.
 * L'endpoint public lookup() n'exige aucune authentification.
 */
class ItemIconController extends Controller
{
    /** Liste paginée des associations, avec recherche par item_name. (admin) */
    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        $icons = ItemIcon::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('item_name', 'like', "%{$search}%")
                ->orWhere('item_name_plural', 'like', "%{$search}%")))
            ->orderBy('item_name')
            ->paginate(50);

        return response()->json([
            'success' => true,
            'icons' => $icons->map(fn (ItemIcon $icon) => $this->present($icon)),
            'meta' => [
                'current_page' => $icons->currentPage(),
                'last_page' => $icons->lastPage(),
                'total' => $icons->total(),
            ],
        ]);
    }

    /**
     * Crée une association : noms (français, anglais ; pluriels facultatifs) → `icon_ref`, donnée comme
     * référence seule ou comme adresse complète de l'image. (admin)
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            ...ItemIcon::nameRules($request->all()),
            'icon_ref' => ItemIcon::iconRefRules(),
        ]);

        $icon = ItemIcon::create([...$validated, 'icon_ref' => ItemIcon::parseIconRef((string) $validated['icon_ref'])]);

        return response()->json(['success' => true, 'icon' => $this->present($icon)], 201);
    }

    /**
     * Corrige une association existante : les quatre noms (absent = inchangé, vide = retiré, sauf `item_name`
     * qui ne se vide pas) et `icon_ref` (référence ou adresse). (admin)
     */
    public function update(Request $request, ItemIcon $icon): JsonResponse
    {
        $validated = $request->validate([
            ...ItemIcon::nameRules($request->all(), $icon),
            'icon_ref' => ItemIcon::iconRefRules(),
        ]);

        $icon->update([...$validated, 'icon_ref' => ItemIcon::parseIconRef((string) $validated['icon_ref'])]);

        return response()->json(['success' => true, 'icon' => $this->present($icon->fresh())]);
    }

    /** Supprime une association. L'item perdra son icône dans les exports futurs. (admin) */
    public function destroy(ItemIcon $icon): JsonResponse
    {
        $icon->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Résout les icônes d'une liste de noms d'items. (public, sans authentification)
     *
     * GET /api/v1/item-icons?names[]=Miches+de+pain&names[]=Capes
     * → { "success": true, "icons": { "Miches de pain": 50 }, "icon_refs": { "Capes": "1089_2" } }
     *
     * `icons` ne porte que des ENTIERS : les références faites de chiffres seuls (le site en production ne lit
     * que cette clé et ne garde que des entiers). Toute autre référence (variante `1089_2`, code `PainDEpice`)
     * arrive dans `icon_refs`, en texte. Un nom n'est jamais dans les deux.
     *
     * Seuls les items ayant une association sont inclus. 🔴 Chaque clé est le nom **tel que demandé**
     * (jamais celui enregistré) : le site retrouve ainsi ses propres noms dans la réponse, quelle que
     * soit la casse de son collage. Le rapprochement se fait en PHP (`ItemIcon::normalizeName`) sur
     * tout le référentiel, quelques centaines de lignes : un seul résultat, identique sur SQLite et
     * MariaDB.
     */
    public function lookup(Request $request): JsonResponse
    {
        $request->validate([
            'names' => ['required', 'array', 'max:200'],
            'names.*' => ['required', 'string', 'max:150'],
        ]);

        // Colonne par colonne, dans l'ordre de `NAME_COLUMNS` : un nom qui serait le singulier français d'une ligne
        // et le nom anglais d'une autre désigne la première. Dans une colonne, la ligne la plus ancienne gagne.
        $rows = ItemIcon::query()->orderBy('id')->get([...ItemIcon::NAME_COLUMNS, 'icon_ref']);
        $index = [];
        foreach (ItemIcon::NAME_COLUMNS as $column) {
            foreach ($rows as $row) {
                $name = $row->getAttribute($column);
                if (is_string($name) && $name !== '') {
                    $index[ItemIcon::normalizeName($name)] ??= $row;
                }
            }
        }

        $icons = [];
        $refs = [];
        foreach (array_unique($request->input('names', [])) as $name) {
            $row = $index[ItemIcon::normalizeName($name)] ?? null;
            if ($row === null) {
                continue;
            }
            if ($row->hasNumericRef()) {
                $icons[$name] = (int) $row->icon_ref;
            } else {
                $refs[$name] = $row->icon_ref;
            }
        }

        // (object) : `{}` et non `[]` quand rien ne correspond.
        // Cache 24 h imposé par le brief (13/11/2026) : donnée de référence publique qui ne bouge presque jamais.
        return response()
            ->json(['success' => true, 'icons' => (object) $icons, 'icon_refs' => (object) $refs])
            ->header('Cache-Control', 'public, max-age=86400, stale-while-revalidate=3600');
    }

    /**
     * Représentation JSON d'une icône.
     *
     * @return array<string, mixed>
     */
    private function present(ItemIcon $icon): array
    {
        return [
            'id' => $icon->id,
            'item_name' => $icon->item_name,
            'item_name_plural' => $icon->item_name_plural,
            'name_en' => $icon->name_en,
            'name_en_plural' => $icon->name_en_plural,
            'icon_ref' => $icon->icon_ref,
            'icon_url' => $icon->iconUrl(),
        ];
    }
}

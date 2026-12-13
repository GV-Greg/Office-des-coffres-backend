<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\ItemIcon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Référentiel admin des icônes d'items.
 * Les icônes ne sont jamais stockées sur ODC — seule la référence Celsius est conservée, l'URL
 * CDN est construite à la volée. Mention de propriété Celsius visible dans la vue.
 */
class ItemIconController extends Controller
{
    /** Les champs que les formulaires de la page envoient. */
    private const FIELDS = ['item_name', 'item_name_plural', 'icon_ref'];

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search', ''));

        $icons = ItemIcon::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('item_name', 'like', "%{$search}%")
                ->orWhere('item_name_plural', 'like', "%{$search}%")))
            ->orderBy('item_name')
            ->paginate(50)
            ->withQueryString();

        return view('item-icons.index', compact('icons', 'search'));
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->only(self::FIELDS);
        $request->validate([
            ...ItemIcon::nameRules($input),
            'icon_ref' => ItemIcon::iconRefRules(),
        ]);

        ItemIcon::create([...$input, 'icon_ref' => ItemIcon::parseIconRef((string) $input['icon_ref'])]);

        return back()->with('status', __('item_icons.created'));
    }

    public function update(Request $request, ItemIcon $icon): RedirectResponse
    {
        $input = $request->only(self::FIELDS);
        $request->validate([
            ...ItemIcon::nameRules($input, $icon),
            'icon_ref' => ItemIcon::iconRefRules(),
        ]);

        $icon->update([...$input, 'icon_ref' => ItemIcon::parseIconRef((string) $input['icon_ref'])]);

        return back()->with('status', __('item_icons.updated'));
    }

    public function destroy(ItemIcon $icon): RedirectResponse
    {
        $icon->delete();

        return back()->with('status', __('item_icons.deleted'));
    }
}

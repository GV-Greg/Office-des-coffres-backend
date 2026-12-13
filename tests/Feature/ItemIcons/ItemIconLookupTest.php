<?php

use App\Models\ItemIcon;

/*
|--------------------------------------------------------------------------
| Référentiel d'icônes, lot 1 : correspondance (GET /api/v1/item-icons)
|--------------------------------------------------------------------------
*/

function lookupNames(array $names)
{
    return test()->getJson('/api/v1/item-icons?'.http_build_query(['names' => $names]))->assertOk();
}

// ─── 12. Les quatre colonnes ─────────────────────────────────────────────────

test('chacune des quatre colonnes de noms trouve seule', function (string $column) {
    ItemIcon::create([$column => 'Nom de test', 'icon_ref' => '50', ...($column === 'item_name' ? [] : ['item_name' => 'Autre ligne'])]);

    $found = lookupNames(['Nom de test']);

    expect($found->json('icons'))->toBe(['Nom de test' => 50]);
    // Témoin : un nom qui n'est dans aucune colonne ne trouve rien.
    expect(lookupNames(['Nom absent'])->json('icons'))->toBe([]);
})->with(['item_name', 'item_name_plural', 'name_en', 'name_en_plural']);

test('une ligne se retrouve par ses quatre noms, casse ignorée', function () {
    ItemIcon::create([
        'item_name' => 'Épée', 'item_name_plural' => 'Épées', 'name_en' => 'Sword', 'name_en_plural' => 'Swords', 'icon_ref' => '77',
    ]);

    $names = ['épée', 'ÉPÉES', 'SWORD', 'sWoRdS'];
    $icons = lookupNames($names)->json('icons');

    expect($icons)->toBe(['épée' => 77, 'ÉPÉES' => 77, 'SWORD' => 77, 'sWoRdS' => 77]);
});

// ─── 13. Ordre des colonnes ──────────────────────────────────────────────────

test('un nom présent dans deux lignes désigne la ligne de la colonne la plus haute', function (string $high, string $low, bool $highFirst) {
    // Le nom commun « Bouclier » est dans la colonne $high d'une ligne (ref 2) et dans la colonne $low d'une autre (ref 1).
    // L'ordre de création est joué dans les deux sens : l'identifiant ne doit pas décider.
    $make = function (string $column, string $ref) {
        $values = ['icon_ref' => $ref, 'item_name' => 'Ligne '.$ref];
        $values[$column] = 'Bouclier';

        return ItemIcon::create($values);
    };

    if ($highFirst) {
        $make($high, '2');
        $make($low, '1');
    } else {
        $make($low, '1');
        $make($high, '2');
    }

    expect(lookupNames(['Bouclier'])->json('icons'))->toBe(['Bouclier' => 2]);
})->with([
    'name_en contre item_name' => ['item_name', 'name_en'],
    'item_name_plural contre item_name' => ['item_name', 'item_name_plural'],
    'name_en_plural contre item_name' => ['item_name', 'name_en_plural'],
    'name_en contre item_name_plural' => ['item_name_plural', 'name_en'],
    'name_en_plural contre item_name_plural' => ['item_name_plural', 'name_en_plural'],
    'name_en_plural contre name_en' => ['name_en', 'name_en_plural'],
])->with([true, false]);

// ─── 14. icons (entiers) et icon_refs (texte) ────────────────────────────────

test('icons ne porte que des entiers ; les autres références sont dans icon_refs, en texte', function () {
    ItemIcon::create(['item_name' => 'Pain', 'icon_ref' => '1089']);
    ItemIcon::create(['item_name' => 'Cape', 'icon_ref' => '1089_2']);
    ItemIcon::create(['item_name' => 'Pain d\'épice', 'icon_ref' => 'PainDEpice']);

    $response = lookupNames(['Pain', 'Cape', 'Pain d\'épice', 'Inconnu']);

    expect($response->json('icons'))->toBe(['Pain' => 1089])
        ->and($response->json('icon_refs'))->toBe(['Cape' => '1089_2', 'Pain d\'épice' => 'PainDEpice']);

    // Un nom n'est jamais dans les deux.
    expect(array_intersect_key($response->json('icons'), $response->json('icon_refs')))->toBe([]);
    // Le texte de la réponse : l'entier n'est pas entre guillemets, le texte l'est.
    expect($response->getContent())->toContain('"Pain":1089')
        ->toContain('"Cape":"1089_2"');
});

test('une référence faite de chiffres seuls reste un entier, même par un nom anglais ou un pluriel', function () {
    ItemIcon::create(['item_name' => 'Pain', 'name_en_plural' => 'Breads', 'icon_ref' => '1089']);

    $response = lookupNames(['Breads']);

    expect($response->json('icons'))->toBe(['Breads' => 1089])
        ->and($response->json('icon_refs'))->toBe([]);
});

test('les deux clés sont des objets JSON, même vides', function () {
    // Aucune ligne, aucun nom connu.
    $none = lookupNames(['Inconnu']);
    expect($none->getContent())->toContain('"icons":{}')->toContain('"icon_refs":{}');

    // Seulement des entiers : icon_refs reste un objet vide.
    ItemIcon::create(['item_name' => 'Pain', 'icon_ref' => '1089']);
    $onlyInts = lookupNames(['Pain']);
    expect($onlyInts->getContent())->toContain('"icons":{"Pain":1089}')->toContain('"icon_refs":{}');

    // Seulement du texte : icons reste un objet vide.
    ItemIcon::create(['item_name' => 'Cape', 'icon_ref' => '1089_2']);
    $onlyText = lookupNames(['Cape']);
    expect($onlyText->getContent())->toContain('"icons":{}')->toContain('"icon_refs":{"Cape":"1089_2"}');
});

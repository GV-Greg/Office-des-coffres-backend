<?php

use App\Models\ItemIcon;

/*
|--------------------------------------------------------------------------
| Référentiel d'icônes, lot 1 : référence et adresse (ItemIcon)
|--------------------------------------------------------------------------
*/

const CDN_ICON = 'https://lesroyaumes.cdn.oxv.fr/images/items/item';

// ─── iconUrl() ───────────────────────────────────────────────────────────────

test('iconUrl rend la référence entière : numéro, variante ou code', function (string $ref, string $expected) {
    $icon = ItemIcon::create(['item_name' => 'Objet', 'icon_ref' => $ref]);

    expect($icon->fresh()->iconUrl())->toBe($expected);
})->with([
    'numéro' => ['1089', 'https://lesroyaumes.cdn.oxv.fr/images/items/item1089.png'],
    'variante' => ['1089_2', 'https://lesroyaumes.cdn.oxv.fr/images/items/item1089_2.png'],
    'code' => ['PainDEpice', 'https://lesroyaumes.cdn.oxv.fr/images/items/itemPainDEpice.png'],
]);

// ─── Références admises ──────────────────────────────────────────────────────

test('parseIconRef rend la référence seule telle quelle', function (string $ref) {
    expect(ItemIcon::parseIconRef($ref))->toBe($ref)
        ->and(ItemIcon::isIconRef($ref))->toBeTrue();
})->with([
    'numéro' => ['1089'],
    'un chiffre' => ['1'],
    'variante' => ['1089_2'],
    'code' => ['PainDEpice'],
    'code avec chiffres et tiret bas' => ['Pain_2b'],
    'code d une lettre' => ['a'],
]);

test('parseIconRef lit une adresse complète du CDN et rend la référence', function (string $ref) {
    expect(ItemIcon::parseIconRef(CDN_ICON.$ref.'.png'))->toBe($ref);
})->with(['1089', '1089_2', 'PainDEpice']);

test('parseIconRef et la longueur : 40 caractères passent, 41 non', function () {
    $code40 = 'A'.str_repeat('b', 39);
    $code41 = 'A'.str_repeat('b', 40);
    $num40 = '1'.str_repeat('0', 39);
    $num41 = '1'.str_repeat('0', 40);

    expect(strlen($code40))->toBe(40)
        ->and(ItemIcon::parseIconRef($code40))->toBe($code40)
        ->and(ItemIcon::parseIconRef(CDN_ICON.$code40.'.png'))->toBe($code40)
        ->and(ItemIcon::parseIconRef($num40))->toBe($num40)
        ->and(ItemIcon::parseIconRef($code41))->toBeNull()
        ->and(ItemIcon::parseIconRef(CDN_ICON.$code41.'.png'))->toBeNull()
        ->and(ItemIcon::parseIconRef($num41))->toBeNull();
});

// ─── Références et adresses refusées ─────────────────────────────────────────

test('parseIconRef rend null pour une adresse qui n\'est pas celle du CDN en https, nue', function (string $input) {
    expect(ItemIcon::parseIconRef($input))->toBeNull();
})->with([
    'autre hôte' => ['https://exemple.fr/images/items/item1089.png'],
    'autre sous-domaine' => ['https://cdn.oxv.fr/images/items/item1089.png'],
    'http au lieu de https' => ['http://lesroyaumes.cdn.oxv.fr/images/items/item1089.png'],
    'paramètre derrière' => ['https://lesroyaumes.cdn.oxv.fr/images/items/item1089.png?x=1'],
    'autre extension' => ['https://lesroyaumes.cdn.oxv.fr/images/items/item1089.jpg'],
    'autre dossier' => ['https://lesroyaumes.cdn.oxv.fr/images/autres/item1089.png'],
]);

test('parseIconRef rend null pour une forme de référence non admise', function (string $input) {
    expect(ItemIcon::parseIconRef($input))->toBeNull()
        ->and(ItemIcon::parseIconRef(CDN_ICON.$input.'.png'))->toBeNull();
})->with([
    'zéro en tête' => ['089'],
    'variante vide' => ['1089_'],
    'chiffre puis lettres' => ['12ab'],
    'espace' => ['Pain DEpice'],
    'tiret' => ['Pain-DEpice'],
    'point' => ['Pain.DEpice'],
    'accent' => ['Pâin'],
    'barre oblique' => ['Pain/DEpice'],
    'variante à zéro en tête' => ['1089_02'],
    'vide' => [''],
]);

test('un caractère interdit est refusé même au milieu d\'un numéro', function (string $input) {
    expect(ItemIcon::parseIconRef($input))->toBeNull();
})->with(['10 89', '10-89', '10.89', '10é89', '10/89']);

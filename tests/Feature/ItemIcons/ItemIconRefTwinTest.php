<?php

use App\Models\ItemIcon;

/*
|--------------------------------------------------------------------------
| Jumeau PHP/JS : la forme d'une référence d'icône
|--------------------------------------------------------------------------
| ⚠️ JUMEAU de `tests/eco/itemIconRefTwin.unit.test.js` (frontend). La forme est écrite deux fois
| (`ItemIcon::ICON_REF_REGEX` ici, `ITEM_ICON_REF_REGEX` dans le site) : les deux tests jouent LA MÊME
| table de cas. Un cas ajouté ou retiré d'un côté se reporte de l'autre, à l'identique et dans le même ordre.
*/

dataset('références admises (jumeau)', fn () => [
    '1', '50', '1089', '1089_2', '10_20', 'PainDEpice', 'Pain_2b', 'a', 'A1_b_',
    'A'.str_repeat('b', 39), '1'.str_repeat('0', 39),
]);

dataset('références refusées (jumeau)', fn () => [
    '', '0', '089', '007', '1089_', '1089_0', '1089_02', '1089_2_3', '_2', '_abc', '12ab',
    'Pain DEpice', 'Pain-DEpice', 'Pain.DEpice', 'Pâin', 'Pain/DEpice', '../x', ' 1089', '1089 ', "1089\n",
    '1089_2][/img]', '50.png?x=1',
    'A'.str_repeat('b', 40), '1'.str_repeat('0', 40),
]);

test('jumeau : le motif d\'adresse et la longueur sont ceux du site', function () {
    expect(ItemIcon::CDN_URL_PATTERN)->toBe('https://lesroyaumes.cdn.oxv.fr/images/items/item%s.png')
        ->and(ItemIcon::ICON_REF_MAX)->toBe(40);
});

test('jumeau : une référence admise l\'est, et son adresse est écrite en entier', function (string $ref) {
    expect(ItemIcon::isIconRef($ref))->toBeTrue()
        ->and((new ItemIcon(['icon_ref' => $ref]))->iconUrl())
        ->toBe('https://lesroyaumes.cdn.oxv.fr/images/items/item'.$ref.'.png');
})->with('références admises (jumeau)');

test('jumeau : une référence refusée l\'est', function (string $ref) {
    expect(ItemIcon::isIconRef($ref))->toBeFalse();
})->with('références refusées (jumeau)');

test('jumeau : la page d\'administration reçoit le motif, la forme et la longueur du modèle pour son aperçu', function () {
    $view = (string) file_get_contents(resource_path('views/item-icons/index.blade.php'));

    expect($view)->toContain('@js(\App\Models\ItemIcon::CDN_URL_PATTERN)')
        ->toContain('@js(\App\Models\ItemIcon::ICON_REF_REGEX)')
        ->toContain('@js(\App\Models\ItemIcon::ICON_REF_MAX)');
});

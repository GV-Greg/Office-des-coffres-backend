<?php

use App\Models\ItemIcon;
use App\Services\ItemIconImport;
use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| Référentiel d'icônes, lot 1 : import (ItemIconImport et item-icons:import)
|--------------------------------------------------------------------------
*/

function importEntry(string $name, string $singular, string $ref): array
{
    return [
        'name' => $name,
        'name_singular' => $singular,
        'icon_url' => 'https://lesroyaumes.cdn.oxv.fr/images/items/item'.$ref.'.png',
    ];
}

/** Photographie de la table, pour prouver qu'une ligne n'a pas bougé. */
function iconsSnapshot(): array
{
    return ItemIcon::query()->orderBy('id')->get()
        ->map(fn (ItemIcon $i) => $i->only(['id', 'item_name', 'item_name_plural', 'name_en', 'name_en_plural', 'icon_ref']))
        ->all();
}

/** Lit le nombre d'une ligne du tableau que la commande affiche. */
function importCount(string $output, string $key): int
{
    $label = __('item_icons.import.'.$key);
    expect(preg_match('/\|\s*'.preg_quote($label, '/').'\s*\|\s*(\d+)\s*\|/u', $output, $m))->toBe(1, "ligne « {$label} » absente de la sortie");

    return (int) $m[1];
}

// ─── 4. Simulation ───────────────────────────────────────────────────────────

test('simulation : run(false) n\'écrit rien et rend le même rapport que l\'écriture', function () {
    ItemIcon::create(['item_name' => 'Pelle', 'icon_ref' => '7']);
    $items = [
        importEntry('Épées', 'Épée', '10'),            // créée
        importEntry('Pelles', 'Pelle', '7'),           // pluriel ajouté
        importEntry('Hache', 'Hache', '11'),           // créée
        importEntry('Haches', 'Hache', '11'),          // pluriel ajouté à la ligne créée par ce passage
        ['name' => 'Marteau', 'name_singular' => 'Marteau', 'icon_url' => 'https://exemple.fr/item12.png'], // rejetée
    ];
    $before = iconsSnapshot();

    $dry = app(ItemIconImport::class)->run($items, false);

    expect($dry['created'])->toHaveCount(2)
        ->and($dry['enriched'])->toHaveCount(2)
        ->and($dry['rejected'])->toHaveCount(1)
        ->and(ItemIcon::count())->toBe(1)
        ->and(iconsSnapshot())->toBe($before)
        ->and(ItemIcon::where('item_name', 'Épée')->exists())->toBeFalse();

    $real = app(ItemIconImport::class)->run($items, true);

    expect($real)->toBe($dry)
        ->and(ItemIcon::count())->toBe(3)
        ->and(ItemIcon::where('item_name', 'Pelle')->value('item_name_plural'))->toBe('Pelles');
});

test('simulation : la commande sans --force n\'écrit rien et affiche les mêmes comptes que --force', function () {
    expect(ItemIcon::count())->toBe(0);

    expect(Artisan::call('item-icons:import'))->toBe(0);
    $dryOutput = Artisan::output();
    expect(ItemIcon::count())->toBe(0)
        ->and($dryOutput)->toContain(__('item_icons.import.dry_run'));

    expect(Artisan::call('item-icons:import', ['--force' => true]))->toBe(0);
    $realOutput = Artisan::output();
    expect(ItemIcon::count())->toBeGreaterThan(0)
        ->and($realOutput)->not->toContain(__('item_icons.import.dry_run'));

    foreach (['read', 'created', 'identical', 'enriched', 'conflicts', 'rejected'] as $key) {
        expect(importCount($dryOutput, $key))->toBe(importCount($realOutput, $key));
    }
});

// ─── 5. Création ─────────────────────────────────────────────────────────────

test('--force : une entrée inconnue crée une ligne, le singulier et le pluriel du jeu', function () {
    $report = app(ItemIconImport::class)->run([importEntry('Épées', 'Épée', '10')], true);

    expect($report['created'])->toBe(['Épée'])
        ->and($report['identical'])->toBe(0)
        ->and($report['enriched'])->toBe([])
        ->and($report['conflicts'])->toBe([])
        ->and($report['rejected'])->toBe([])
        ->and(ItemIcon::count())->toBe(1);

    $line = ItemIcon::firstOrFail();
    expect($line->item_name)->toBe('Épée')
        ->and($line->item_name_plural)->toBe('Épées')
        ->and($line->icon_ref)->toBe('10');
});

test('--force : un nom identique à son singulier crée une ligne sans pluriel', function () {
    app(ItemIconImport::class)->run([importEntry('Marteau', 'Marteau', '12')], true);

    expect(ItemIcon::firstOrFail()->item_name_plural)->toBeNull();
});

// ─── 6. Idempotence ──────────────────────────────────────────────────────────

test('un second passage ne crée ni ne change rien : tout est identique', function () {
    $items = [
        importEntry('Épées', 'Épée', '10'),
        importEntry('Marteau', 'Marteau', '12'),
        importEntry('Pain d\'épice', 'Pain d\'épice', 'PainDEpice'),
    ];
    $first = app(ItemIconImport::class)->run($items, true);
    expect($first['created'])->toHaveCount(3);
    $after = iconsSnapshot();

    $second = app(ItemIconImport::class)->run($items, true);

    expect($second)->toBe([
        'created' => [], 'identical' => 3, 'enriched' => [], 'conflicts' => [], 'rejected' => [],
        'added' => ['item_name_plural' => 0, 'name_en' => 0, 'name_en_plural' => 0], 'english_skipped' => [],
    ])
        ->and(iconsSnapshot())->toBe($after);
});

test('un second passage avec pluriel déjà ajouté reste identique', function () {
    $items = [importEntry('Hache', 'Hache', '11'), importEntry('Haches', 'Hache', '11')];
    $first = app(ItemIconImport::class)->run($items, true);
    expect($first['created'])->toHaveCount(1)->and($first['enriched'])->toHaveCount(1);

    $second = app(ItemIconImport::class)->run($items, true);

    expect($second['identical'])->toBe(2)
        ->and($second['created'])->toBe([])
        ->and($second['enriched'])->toBe([])
        ->and($second['conflicts'])->toBe([]);
});

// ─── 7. La base gagne ────────────────────────────────────────────────────────

test('la base gagne : une autre référence n\'est pas modifiée et l\'entrée est un conflit', function (string $stored, string $file) {
    ItemIcon::create(['item_name' => 'Hache', 'icon_ref' => $stored]);
    $before = iconsSnapshot();

    $report = app(ItemIconImport::class)->run([importEntry('Haches', 'Hache', $file)], true);

    expect($report['conflicts'])->toHaveCount(1)
        ->and($report['created'])->toBe([])
        ->and($report['enriched'])->toBe([])
        ->and($report['identical'])->toBe(0)
        ->and(iconsSnapshot())->toBe($before);
})->with([
    'autre numéro' => ['1089', '1090'],
    'autre variante' => ['1089_2', '1089_3'],
    'variante contre numéro' => ['1089', '1089_2'],
    'même code, autre casse' => ['PainDEpice', 'paindepice'],
    'même code, casse inverse' => ['paindepice', 'PainDEpice'],
]);

test('la base gagne : le témoin, même référence, n\'est pas un conflit', function () {
    ItemIcon::create(['item_name' => 'Hache', 'icon_ref' => 'PainDEpice']);

    $report = app(ItemIconImport::class)->run([importEntry('Hache', 'Hache', 'PainDEpice')], true);

    expect($report['conflicts'])->toBe([])
        ->and($report['identical'])->toBe(1);
});

// ─── 8. Pluriel ──────────────────────────────────────────────────────────────

test('une ligne de même référence sans pluriel reçoit le pluriel du fichier', function () {
    ItemIcon::create(['item_name' => 'Hache', 'icon_ref' => '11']);

    $report = app(ItemIconImport::class)->run([importEntry('Haches', 'Hache', '11')], true);

    expect($report['enriched'])->toHaveCount(1)
        ->and($report['created'])->toBe([])
        ->and($report['conflicts'])->toBe([])
        ->and(ItemIcon::count())->toBe(1)
        ->and(ItemIcon::firstOrFail()->item_name_plural)->toBe('Haches');
});

test('un pluriel déjà rempli n\'est jamais remplacé : conflit', function () {
    ItemIcon::create(['item_name' => 'Hache', 'item_name_plural' => 'Haches', 'icon_ref' => '11']);
    $before = iconsSnapshot();

    $report = app(ItemIconImport::class)->run([importEntry('Hachettes', 'Hache', '11')], true);

    expect($report['conflicts'])->toHaveCount(1)
        ->and($report['enriched'])->toBe([])
        ->and($report['identical'])->toBe(0)
        ->and(iconsSnapshot())->toBe($before)
        ->and(ItemIcon::firstOrFail()->item_name_plural)->toBe('Haches');
});

test('« Hache » puis « Haches » donnent une ligne et un enrichissement', function () {
    $report = app(ItemIconImport::class)->run([
        importEntry('Hache', 'Hache', '11'),
        importEntry('Haches', 'Hache', '11'),
    ], true);

    expect($report['created'])->toBe(['Hache'])
        ->and($report['enriched'])->toHaveCount(1)
        ->and($report['conflicts'])->toBe([])
        ->and(ItemIcon::count())->toBe(1);

    $line = ItemIcon::firstOrFail();
    expect($line->item_name)->toBe('Hache')
        ->and($line->item_name_plural)->toBe('Haches')
        ->and($line->icon_ref)->toBe('11');
});

// ─── 9. Singulier et pluriel sur deux lignes ─────────────────────────────────

test('le singulier sur une ligne et le pluriel sur une autre : conflit, rien d\'écrit', function (array $second) {
    ItemIcon::create(['item_name' => 'Hache', 'icon_ref' => '11']);
    ItemIcon::create([...$second, 'icon_ref' => '11']);
    $before = iconsSnapshot();

    $report = app(ItemIconImport::class)->run([importEntry('Haches', 'Hache', '11')], true);

    expect($report['conflicts'])->toHaveCount(1)
        ->and($report['created'])->toBe([])
        ->and($report['enriched'])->toBe([])
        ->and($report['identical'])->toBe(0)
        ->and(ItemIcon::count())->toBe(2)
        ->and(iconsSnapshot())->toBe($before);
})->with([
    'pluriel comme singulier d une autre ligne' => [['item_name' => 'Haches']],
    'pluriel comme pluriel d une autre ligne' => [['item_name' => 'Hachette', 'item_name_plural' => 'Haches']],
]);

// ─── 10. Adresses refusées ───────────────────────────────────────────────────

test('une adresse non admise est rejetée et rien n\'est écrit pour elle', function (string $url) {
    $report = app(ItemIconImport::class)->run([
        ['name' => 'Marteau', 'name_singular' => 'Marteau', 'icon_url' => $url],
        importEntry('Hache', 'Hache', '11'), // témoin : l'entrée valide passe
    ], true);

    expect($report['rejected'])->toHaveCount(1)
        ->and($report['created'])->toBe(['Hache'])
        ->and(ItemIcon::count())->toBe(1)
        ->and(ItemIcon::where('item_name', 'Marteau')->exists())->toBeFalse();
})->with([
    'autre hôte' => ['https://exemple.fr/images/items/item12.png'],
    'http' => ['http://lesroyaumes.cdn.oxv.fr/images/items/item12.png'],
    'paramètre' => ['https://lesroyaumes.cdn.oxv.fr/images/items/item12.png?x=1'],
    'autre extension' => ['https://lesroyaumes.cdn.oxv.fr/images/items/item12.jpg'],
    'zéro en tête' => ['https://lesroyaumes.cdn.oxv.fr/images/items/item012.png'],
    'forme inconnue' => ['https://lesroyaumes.cdn.oxv.fr/images/items/item12-b.png'],
    'référence seule' => ['12'],
    'vide' => [''],
]);

test('une adresse sans numéro mais admise est importée', function () {
    $report = app(ItemIconImport::class)->run([
        importEntry('Pains d\'épice', 'Pain d\'épice', 'PainDEpice'),
        importEntry('Capes', 'Cape', '1089_2'),
    ], true);

    expect($report['rejected'])->toBe([])
        ->and($report['created'])->toHaveCount(2)
        ->and(ItemIcon::where('item_name', 'Pain d\'épice')->value('icon_ref'))->toBe('PainDEpice')
        ->and(ItemIcon::where('item_name', 'Cape')->value('icon_ref'))->toBe('1089_2');
});

// ─── 11. Le vrai fichier ─────────────────────────────────────────────────────

test('la commande sur le vrai fichier, base vide, --force : 748 lignes, 2 enrichis, ni rejet ni conflit', function () {
    expect(ItemIcon::count())->toBe(0);

    expect(Artisan::call('item-icons:import', ['--force' => true]))->toBe(0);
    $output = Artisan::output();

    expect(importCount($output, 'read'))->toBe(750)
        ->and(importCount($output, 'created'))->toBe(748)
        ->and(importCount($output, 'enriched'))->toBe(2)
        ->and(importCount($output, 'conflicts'))->toBe(0)
        ->and(importCount($output, 'rejected'))->toBe(0)
        ->and(ItemIcon::count())->toBe(748)
        ->and(ItemIcon::whereNotNull('item_name_plural')->count())->toBeGreaterThanOrEqual(2);

    // Relançable : au second passage rien ne change.
    expect(Artisan::call('item-icons:import', ['--force' => true]))->toBe(0);
    $again = Artisan::output();
    expect(importCount($again, 'created'))->toBe(0)
        ->and(importCount($again, 'enriched'))->toBe(0)
        ->and(importCount($again, 'conflicts'))->toBe(0)
        ->and(ItemIcon::count())->toBe(748);
});

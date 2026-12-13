<?php

use App\Models\ItemIcon;
use App\Services\ItemIconImport;
use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| Référentiel d'icônes, lot 2 : noms anglais dans l'import
|--------------------------------------------------------------------------
| Un nom anglais du fichier n'est écrit que si sa place est VIDE et que le nom est LIBRE. La base gagne toujours.
*/

function englishEntry(string $name, string $singular, string $ref, ?string $en = null, ?string $enPlural = null): array
{
    return array_filter([
        'name' => $name,
        'name_singular' => $singular,
        'icon_url' => 'https://lesroyaumes.cdn.oxv.fr/images/items/item'.$ref.'.png',
        'name_en' => $en,
        'name_en_plural' => $enPlural,
    ], fn ($value) => $value !== null);
}

function englishSnapshot(): array
{
    return ItemIcon::query()->orderBy('id')->get()
        ->map(fn (ItemIcon $i) => $i->only(['item_name', 'item_name_plural', 'name_en', 'name_en_plural', 'icon_ref']))
        ->all();
}

test('une ligne créée reçoit ses deux noms anglais', function () {
    $report = app(ItemIconImport::class)->run([englishEntry('Capes', 'Cape', '1089_2', 'Cloak', 'Cloaks')], true);

    expect($report['created'])->toBe(['Cape'])
        ->and($report['added'])->toBe(['item_name_plural' => 0, 'name_en' => 1, 'name_en_plural' => 1])
        ->and($report['english_skipped'])->toBe([])
        ->and(englishSnapshot())->toBe([
            ['item_name' => 'Cape', 'item_name_plural' => 'Capes', 'name_en' => 'Cloak', 'name_en_plural' => 'Cloaks', 'icon_ref' => '1089_2'],
        ]);
});

test('une ligne existante sans nom anglais est enrichie, et le second passage est identique', function () {
    ItemIcon::create(['item_name' => 'Cape', 'item_name_plural' => 'Capes', 'icon_ref' => '1089_2']);
    $items = [englishEntry('Capes', 'Cape', '1089_2', 'Cloak', 'Cloaks')];

    $first = app(ItemIconImport::class)->run($items, true);

    expect($first['enriched'])->toBe(['Cape → Cloak, Cloaks'])
        ->and($first['identical'])->toBe(0)
        ->and($first['added'])->toBe(['item_name_plural' => 0, 'name_en' => 1, 'name_en_plural' => 1])
        ->and(ItemIcon::firstOrFail()->only(['name_en', 'name_en_plural']))->toBe(['name_en' => 'Cloak', 'name_en_plural' => 'Cloaks']);

    $second = app(ItemIconImport::class)->run($items, true);

    expect($second['identical'])->toBe(1)
        ->and($second['enriched'])->toBe([])
        ->and($second['added'])->toBe(['item_name_plural' => 0, 'name_en' => 0, 'name_en_plural' => 0])
        ->and($second['english_skipped'])->toBe([]);
});

test('le pluriel français et les noms anglais s\'ajoutent dans le même passage', function () {
    ItemIcon::create(['item_name' => 'Cape', 'icon_ref' => '1089_2']);

    $report = app(ItemIconImport::class)->run([englishEntry('Capes', 'Cape', '1089_2', 'Cloak')], true);

    expect($report['enriched'])->toBe(['Cape → Capes, Cloak'])
        ->and($report['added'])->toBe(['item_name_plural' => 1, 'name_en' => 1, 'name_en_plural' => 0]);
});

test('la base gagne : un nom anglais déjà rempli n\'est jamais remplacé', function () {
    ItemIcon::create(['item_name' => 'Cape', 'item_name_plural' => 'Capes', 'name_en' => 'Cape of the admin', 'icon_ref' => '1089_2']);
    $before = englishSnapshot();

    $report = app(ItemIconImport::class)->run([englishEntry('Capes', 'Cape', '1089_2', 'Cloak')], true);

    expect(englishSnapshot())->toBe($before)
        ->and($report['identical'])->toBe(1)
        ->and($report['added']['name_en'])->toBe(0)
        ->and($report['english_skipped'])->toHaveCount(1)
        ->and($report['english_skipped'][0])->toContain('Cloak')->toContain('Cape of the admin');
});

test('la base gagne : un seul des deux noms anglais est libre, lui seul est écrit', function () {
    ItemIcon::create(['item_name' => 'Cape', 'item_name_plural' => 'Capes', 'name_en' => 'Cape of the admin', 'icon_ref' => '1089_2']);

    $report = app(ItemIconImport::class)->run([englishEntry('Capes', 'Cape', '1089_2', 'Cloak', 'Cloaks')], true);

    expect(ItemIcon::firstOrFail()->only(['name_en', 'name_en_plural']))->toBe(['name_en' => 'Cape of the admin', 'name_en_plural' => 'Cloaks'])
        ->and($report['enriched'])->toBe(['Cape → Cloaks'])
        ->and($report['english_skipped'])->toHaveCount(1);
});

test('un nom anglais porté par une autre ligne est écarté, quelle que soit la colonne', function (string $column) {
    // L'autre ligne porte « Cloak » dans la colonne essayée.
    ItemIcon::create([...['item_name' => 'Manteau', 'icon_ref' => '12'], $column => 'Cloak']);
    ItemIcon::create(['item_name' => 'Cape', 'item_name_plural' => 'Capes', 'icon_ref' => '1089_2']);
    $before = englishSnapshot();

    $report = app(ItemIconImport::class)->run([englishEntry('Capes', 'Cape', '1089_2', 'cloak')], true);

    expect(englishSnapshot())->toBe($before)
        ->and($report['identical'])->toBe(1)
        ->and($report['english_skipped'])->toHaveCount(1);
})->with(['item_name', 'item_name_plural', 'name_en', 'name_en_plural']);

test('un nom anglais qui ne diffère d\'un nom d\'une autre ligne que par un accent est écarté', function () {
    ItemIcon::create(['item_name' => 'Pâté', 'icon_ref' => '12']);
    ItemIcon::create(['item_name' => 'Tourte', 'icon_ref' => '13']);

    $report = app(ItemIconImport::class)->run([englishEntry('Tourte', 'Tourte', '13', 'Pate')], true);

    expect(ItemIcon::where('item_name', 'Tourte')->value('name_en'))->toBeNull()
        ->and($report['english_skipped'])->toHaveCount(1);
});

test('un nom anglais identique à un nom français de la même ligne n\'est pas écrit, sans alerte', function () {
    $report = app(ItemIconImport::class)->run([englishEntry('Oranges', 'Orange', '14', 'Orange', 'Oranges')], true);

    expect(ItemIcon::firstOrFail()->only(['name_en', 'name_en_plural']))->toBe(['name_en' => null, 'name_en_plural' => null])
        ->and($report['created'])->toBe(['Orange'])
        ->and($report['english_skipped'])->toBe([])
        ->and($report['added'])->toBe(['item_name_plural' => 0, 'name_en' => 0, 'name_en_plural' => 0]);
});

test('un pluriel anglais identique au singulier anglais n\'est écrit qu\'une fois', function () {
    app(ItemIconImport::class)->run([englishEntry('Bottes', 'Bottes', '15', 'Boots', 'boots')], true);

    expect(ItemIcon::firstOrFail()->only(['name_en', 'name_en_plural']))->toBe(['name_en' => 'Boots', 'name_en_plural' => null]);
});

test('un nom anglais trop long est écarté, le reste de la ligne est importé', function () {
    $report = app(ItemIconImport::class)->run([englishEntry('Cape', 'Cape', '16', str_repeat('x', 151))], true);

    expect(ItemIcon::firstOrFail()->name_en)->toBeNull()
        ->and($report['created'])->toBe(['Cape'])
        ->and($report['english_skipped'])->toHaveCount(1);
});

// Décision de Greg (13/12/2026) : une ligne en conflit reçoit quand même ses noms anglais vides et libres.
test('une ligne en conflit sur la référence reçoit ses noms anglais ; sa référence et son français ne bougent pas', function () {
    ItemIcon::create(['item_name' => 'Cape', 'icon_ref' => '99']);

    $report = app(ItemIconImport::class)->run([englishEntry('Capes', 'Cape', '1089_2', 'Cloak', 'Cloaks')], true);

    expect(englishSnapshot())->toBe([
        ['item_name' => 'Cape', 'item_name_plural' => null, 'name_en' => 'Cloak', 'name_en_plural' => 'Cloaks', 'icon_ref' => '99'],
    ])
        ->and($report['conflicts'])->toHaveCount(1)
        ->and($report['conflicts'][0])->toContain('Cloak, Cloaks')
        ->and($report['enriched'])->toBe([])
        ->and($report['identical'])->toBe(0)
        ->and($report['added'])->toBe(['item_name_plural' => 0, 'name_en' => 1, 'name_en_plural' => 1]);
});

test('une ligne sans place libre pour le nom français reçoit ses noms anglais, le conflit reste compté', function () {
    // Le cas de la production : la ligne est trouvée par son pluriel, son singulier porte une faute.
    ItemIcon::create(['item_name' => 'Cuvée spéciales', 'item_name_plural' => 'Cuvées spéciales', 'icon_ref' => '50']);

    $report = app(ItemIconImport::class)->run([englishEntry('Cuvées spéciales', 'Cuvée spéciale', '50', 'Special vintage')], true);

    expect(englishSnapshot())->toBe([
        ['item_name' => 'Cuvée spéciales', 'item_name_plural' => 'Cuvées spéciales', 'name_en' => 'Special vintage', 'name_en_plural' => null, 'icon_ref' => '50'],
    ])
        ->and($report['conflicts'])->toHaveCount(1)
        ->and($report['conflicts'][0])->toContain('Special vintage')
        ->and($report['added']['name_en'])->toBe(1);
});

test('une ligne en conflit garde un nom anglais déjà rempli, et un second passage n\'ajoute plus rien', function () {
    ItemIcon::create(['item_name' => 'Cape', 'name_en' => 'Cape of the admin', 'icon_ref' => '99']);
    $items = [englishEntry('Capes', 'Cape', '1089_2', 'Cloak', 'Cloaks')];

    $first = app(ItemIconImport::class)->run($items, true);

    expect(ItemIcon::firstOrFail()->only(['name_en', 'name_en_plural']))->toBe(['name_en' => 'Cape of the admin', 'name_en_plural' => 'Cloaks'])
        ->and($first['conflicts'])->toHaveCount(1)
        ->and($first['english_skipped'])->toHaveCount(1)
        ->and($first['added'])->toBe(['item_name_plural' => 0, 'name_en' => 0, 'name_en_plural' => 1]);

    $second = app(ItemIconImport::class)->run($items, true);

    expect($second['conflicts'])->toHaveCount(1)
        ->and($second['conflicts'][0])->not->toContain('Cloaks')
        ->and($second['added'])->toBe(['item_name_plural' => 0, 'name_en' => 0, 'name_en_plural' => 0]);
});

test('exception : deux noms français qui mènent à deux lignes différentes, aucun nom anglais n\'est ajouté', function () {
    ItemIcon::create(['item_name' => 'Cape', 'icon_ref' => '1089_2']);
    ItemIcon::create(['item_name' => 'Capes', 'icon_ref' => '1089_2']);
    $before = englishSnapshot();

    $report = app(ItemIconImport::class)->run([englishEntry('Capes', 'Cape', '1089_2', 'Cloak', 'Cloaks')], true);

    expect(englishSnapshot())->toBe($before)
        ->and($report['conflicts'])->toHaveCount(1)
        ->and($report['added'])->toBe(['item_name_plural' => 0, 'name_en' => 0, 'name_en_plural' => 0])
        ->and($report['english_skipped'])->toBe([]);
});

test('simulation d\'une ligne en conflit : rien n\'est écrit, et le rapport est celui de l\'écriture', function () {
    ItemIcon::create(['item_name' => 'Cape', 'icon_ref' => '99']);
    $items = [englishEntry('Capes', 'Cape', '1089_2', 'Cloak', 'Cloaks')];
    $before = englishSnapshot();

    $dry = app(ItemIconImport::class)->run($items, false);

    expect(englishSnapshot())->toBe($before)
        ->and($dry['added'])->toBe(['item_name_plural' => 0, 'name_en' => 1, 'name_en_plural' => 1])
        ->and(app(ItemIconImport::class)->run($items, true))->toBe($dry);
});

test('simulation : aucun nom anglais n\'est écrit, et le rapport est celui de l\'écriture', function () {
    ItemIcon::create(['item_name' => 'Cape', 'item_name_plural' => 'Capes', 'icon_ref' => '1089_2']);
    ItemIcon::create(['item_name' => 'Manteau', 'name_en' => 'Coat', 'icon_ref' => '12']);
    $items = [
        englishEntry('Capes', 'Cape', '1089_2', 'Cloak', 'Cloaks'),   // enrichie
        englishEntry('Épées', 'Épée', '10', 'Sword', 'Swords'),       // créée avec ses noms anglais
        englishEntry('Manteau', 'Manteau', '12', 'Mantle'),           // place prise : écarté
        englishEntry('Pelles', 'Pelle', '7', 'Coat'),                 // nom d'une autre ligne : écarté
    ];
    $before = englishSnapshot();

    $dry = app(ItemIconImport::class)->run($items, false);

    expect(englishSnapshot())->toBe($before)
        ->and($dry['created'])->toHaveCount(2)
        ->and($dry['enriched'])->toHaveCount(1)
        ->and($dry['identical'])->toBe(1)
        ->and($dry['english_skipped'])->toHaveCount(2)
        ->and($dry['added'])->toBe(['item_name_plural' => 0, 'name_en' => 2, 'name_en_plural' => 2]);

    $real = app(ItemIconImport::class)->run($items, true);

    expect($real)->toBe($dry)
        ->and(ItemIcon::where('item_name', 'Cape')->value('name_en'))->toBe('Cloak')
        ->and(ItemIcon::where('item_name', 'Épée')->value('name_en_plural'))->toBe('Swords')
        ->and(ItemIcon::where('item_name', 'Manteau')->value('name_en'))->toBe('Coat')
        ->and(ItemIcon::where('item_name', 'Pelle')->value('name_en'))->toBeNull();
});

test('les cinq compteurs gardent leur somme : une entrée n\'en nourrit qu\'un, noms anglais ou non', function () {
    ItemIcon::create(['item_name' => 'Cape', 'item_name_plural' => 'Capes', 'icon_ref' => '1089_2']);
    ItemIcon::create(['item_name' => 'Hache', 'icon_ref' => '99']);
    $items = [
        englishEntry('Capes', 'Cape', '1089_2', 'Cloak'),
        englishEntry('Épées', 'Épée', '10', 'Sword'),
        englishEntry('Haches', 'Hache', '11', 'Axe'),
        ['name' => 'Marteau', 'name_singular' => 'Marteau', 'icon_url' => 'https://exemple.fr/item12.png', 'name_en' => 'Hammer'],
        englishEntry('Capes', 'Cape', '1089_2', 'Cloak'),
    ];

    $report = app(ItemIconImport::class)->run($items, true);

    $sum = count($report['created']) + $report['identical'] + count($report['enriched'])
        + count($report['conflicts']) + count($report['rejected']);

    // « Hache » est en conflit (référence différente) : elle compte parmi les conflits ET reçoit son nom anglais.
    expect($sum)->toBe(count($items))
        ->and(count($report['conflicts']))->toBe(1)
        ->and(ItemIcon::where('name_en', 'Axe')->exists())->toBeTrue()
        ->and(ItemIcon::where('name_en', 'Hammer')->exists())->toBeFalse();
});

test('la commande affiche les noms anglais écrits et écartés ; la liste des enrichis se replie au-delà de 20', function () {
    // Le vrai fichier, lu sans jamais être réécrit : 25 de ses lignes sont posées sans leur pluriel, la commande
    // les enrichit donc toutes (plus les deux que le fichier enrichit de lui-même).
    $data = json_decode((string) file_get_contents(database_path(ItemIconImport::FILE)), true);
    $withPlural = array_values(array_filter($data['items'], fn (array $item) => $item['name'] !== $item['name_singular']));
    $seen = [];
    foreach ($withPlural as $item) {
        if (count($seen) === 25) {
            break;
        }
        if (isset($seen[$item['name_singular']])) {
            continue;
        }
        $seen[$item['name_singular']] = true;
        ItemIcon::create(['item_name' => $item['name_singular'], 'icon_ref' => ItemIcon::parseIconRef($item['icon_url'])]);
    }
    $first = array_key_first($seen);

    expect(Artisan::call('item-icons:import', ['--force' => true]))->toBe(0);
    $output = Artisan::output();

    expect(importCountLot2($output, 'enriched'))->toBeGreaterThanOrEqual(25)
        ->and($output)->toContain(__('item_icons.import.added_plural'))
        ->toContain(__('item_icons.import.added_en'))
        ->toContain(__('item_icons.import.added_en_plural'))
        ->toContain(__('item_icons.import.english_skipped'))
        ->toContain(__('item_icons.import.enriched_hidden', ['count' => importCountLot2($output, 'enriched')]))
        ->not->toContain('  - '.$first.' → ')
        ->and(ItemIcon::where('item_name', $first)->value('item_name_plural'))->not->toBeNull();

    // Avec -v, la liste revient.
    ItemIcon::query()->whereIn('item_name', array_keys($seen))->update(['item_name_plural' => null]);
    Artisan::call('item-icons:import', ['--force' => true, '-v' => true]);

    expect(Artisan::output())->toContain('  - '.$first.' → ');
});

function importCountLot2(string $output, string $key): int
{
    $label = __('item_icons.import.'.$key);
    expect(preg_match('/\|\s*'.preg_quote($label, '/').'\s*\|\s*(\d+)\s*\|/u', $output, $m))->toBe(1, "ligne « {$label} » absente de la sortie");

    return (int) $m[1];
}

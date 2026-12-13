<?php

use App\Models\ItemIcon;
use App\Models\Role;
use App\Models\User;
use Laravel\Passport\Passport;

/*
|--------------------------------------------------------------------------
| Référentiel d'icônes, lot 2 : page d'administration (recherche, noms anglais, unicité)
|--------------------------------------------------------------------------
*/

function iconsPageAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

function iconsApiAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    Passport::actingAs($admin, [], 'api');

    return $admin;
}

/** Trois lignes que chaque colonne distingue. */
function searchFixtures(): void
{
    ItemIcon::create(['item_name' => 'Miche de pain', 'item_name_plural' => 'Miches de pain', 'name_en' => 'Loaf', 'name_en_plural' => 'Loaves', 'icon_ref' => '50']);
    ItemIcon::create(['item_name' => 'Cape', 'item_name_plural' => 'Capes', 'name_en' => 'Cloak', 'name_en_plural' => 'Cloaks', 'icon_ref' => '1089_2']);
    ItemIcon::create(['item_name' => 'Pain d\'épices', 'item_name_plural' => 'Pains d\'épices', 'icon_ref' => 'PainDEpice']);
}

// ─── Recherche ───────────────────────────────────────────────────────────────

test('recherche : chaque colonne de nom et la référence trouvent seules', function (string $search, array $found) {
    searchFixtures();

    $names = ItemIcon::query()->search($search)->orderBy('id')->pluck('item_name')->all();

    expect($names)->toBe($found);
})->with([
    'singulier français' => ['Miche de', ['Miche de pain']],
    'pluriel français' => ['Capes', ['Cape']],
    'nom anglais' => ['Loaf', ['Miche de pain']],
    'pluriel anglais' => ['Cloaks', ['Cape']],
    'référence à variante' => ['1089_2', ['Cape']],
    'référence en code' => ['PainDE', ['Pain d\'épices']],
    'référence à numéro' => ['50', ['Miche de pain']],
    'morceau commun à deux lignes' => ['pain', ['Miche de pain', 'Pain d\'épices']],
    'rien' => ['Licorne', []],
    'vide : tout' => ['  ', ['Miche de pain', 'Cape', 'Pain d\'épices']],
]);

test('recherche : « % » et « _ » sont pris à la lettre', function () {
    searchFixtures();
    ItemIcon::create(['item_name' => 'Potion à 50% de soin', 'icon_ref' => '7']);
    ItemIcon::create(['item_name' => 'Chaîne', 'icon_ref' => '1089x2']);

    expect(ItemIcon::query()->search('%')->pluck('item_name')->all())->toBe(['Potion à 50% de soin'])
        ->and(ItemIcon::query()->search('1089_2')->pluck('item_name')->all())->toBe(['Cape'])
        ->and(ItemIcon::query()->search('!')->count())->toBe(0);
});

test('page admin : la recherche trouve par le nom anglais et par la référence', function () {
    searchFixtures();
    $admin = iconsPageAdmin();

    $this->actingAs($admin)->get('/item-icons?search=Cloak')
        ->assertOk()->assertSee('Cape')->assertDontSee('Miche de pain');

    $this->actingAs($admin)->get('/item-icons?search=PainDEpice')
        ->assertOk()->assertSee('Pain d\'épices')->assertDontSee('Miche de pain');
});

test('API admin : la recherche porte sur les mêmes colonnes que la page', function () {
    searchFixtures();
    iconsApiAdmin();

    $this->getJson('/api/v1/admin/item-icons?search=Loaves')
        ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('icons.0.item_name', 'Miche de pain');
    $this->getJson('/api/v1/admin/item-icons?search=1089_2')
        ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('icons.0.item_name', 'Cape');
});

test('page admin : la pagination garde la recherche d\'une page à l\'autre', function () {
    foreach (range(1, 60) as $n) {
        ItemIcon::create(['item_name' => sprintf('Objet %02d', $n), 'icon_ref' => (string) $n]);
    }
    ItemIcon::create(['item_name' => 'Autre', 'icon_ref' => '999']);

    $this->actingAs(iconsPageAdmin())->get('/item-icons?search=Objet')
        ->assertOk()
        ->assertSee('Objet 01')
        ->assertDontSee('Objet 51')
        ->assertSee('search=Objet&amp;page=2', false);

    $this->actingAs(iconsPageAdmin())->get('/item-icons?search=Objet&page=2')
        ->assertOk()->assertSee('Objet 51')->assertDontSee('Objet 01')->assertDontSee('Autre');
});

// ─── Noms anglais sur la page ────────────────────────────────────────────────

test('page admin : les colonnes et les champs des deux noms anglais sont là', function () {
    searchFixtures();

    $this->actingAs(iconsPageAdmin())->get('/item-icons')
        ->assertOk()
        ->assertSee(__('item_icons.col_en'))
        ->assertSee('Cloak')
        ->assertSee('Loaves')
        ->assertSee('name="name_en"', false)
        ->assertSee('name="name_en_plural"', false);
});

test('page admin : les noms anglais se saisissent à l\'ajout, se corrigent et se retirent', function () {
    $admin = iconsPageAdmin();

    $this->actingAs($admin)
        ->post('/item-icons', ['item_name' => 'Cape', 'item_name_plural' => 'Capes', 'name_en' => 'Cloak', 'name_en_plural' => 'Cloaks', 'icon_ref' => '1089_2'])
        ->assertSessionHasNoErrors();
    $icon = ItemIcon::firstOrFail();
    expect($icon->only(['name_en', 'name_en_plural']))->toBe(['name_en' => 'Cloak', 'name_en_plural' => 'Cloaks']);

    // Le formulaire de la ligne envoie toujours les cinq champs.
    $this->actingAs($admin)
        ->patch("/item-icons/{$icon->id}", ['item_name' => 'Cape', 'item_name_plural' => 'Capes', 'name_en' => 'Cape (EN)', 'name_en_plural' => 'Capes (EN)', 'icon_ref' => '1089_2'])
        ->assertSessionHasNoErrors();
    expect($icon->fresh()->only(['name_en', 'name_en_plural']))->toBe(['name_en' => 'Cape (EN)', 'name_en_plural' => 'Capes (EN)']);

    $this->actingAs($admin)
        ->patch("/item-icons/{$icon->id}", ['item_name' => 'Cape', 'item_name_plural' => 'Capes', 'name_en' => '', 'name_en_plural' => '', 'icon_ref' => '1089_2'])
        ->assertSessionHasNoErrors();
    expect($icon->fresh()->only(['item_name', 'item_name_plural', 'name_en', 'name_en_plural', 'icon_ref']))
        ->toBe(['item_name' => 'Cape', 'item_name_plural' => 'Capes', 'name_en' => null, 'name_en_plural' => null, 'icon_ref' => '1089_2']);
});

test('page admin : un nom anglais déjà pris, ou identique à un nom français de la ligne, est refusé', function () {
    $admin = iconsPageAdmin();
    ItemIcon::create(['item_name' => 'Cape', 'name_en' => 'Cloak', 'icon_ref' => '1089_2']);

    $this->actingAs($admin)
        ->post('/item-icons', ['item_name' => 'Manteau', 'name_en' => 'Cloak', 'icon_ref' => '12'])
        ->assertSessionHasErrors(['name_en']);
    $this->actingAs($admin)
        ->post('/item-icons', ['item_name' => 'Orange', 'name_en' => 'Orange', 'icon_ref' => '13'])
        ->assertSessionHasErrors(['name_en']);

    expect(ItemIcon::count())->toBe(1);
});

// ─── Unicité par la forme que la base confond (Q17) ──────────────────────────

test('unicité : casse, espaces doubles et accents ne font pas un autre nom', function (string $column, string $sent) {
    $admin = iconsPageAdmin();
    ItemIcon::create(['item_name' => 'Sac de maïs', 'item_name_plural' => 'Sacs de maïs', 'name_en' => 'Bag of corn', 'name_en_plural' => 'Bags of corn', 'icon_ref' => '52']);

    $this->actingAs($admin)
        ->post('/item-icons', [...['item_name' => 'Tout autre'], $column => $sent, 'icon_ref' => '60'])
        ->assertSessionHasErrors([$column => __('item_icons.name_taken')]);

    expect(ItemIcon::count())->toBe(1);
})->with([
    'casse' => ['item_name', 'SAC DE MAÏS'],
    'espaces doubles' => ['item_name', 'Sac  de   maïs'],
    'accent retiré' => ['item_name', 'Sac de mais'],
    'pluriel pris comme singulier, espaces doubles' => ['item_name', 'Sacs  de maïs'],
    'nom anglais pris comme pluriel français' => ['item_name_plural', 'bag  of  CORN'],
    'pluriel anglais pris comme nom anglais' => ['name_en', 'Bags  of corn'],
    'singulier français pris comme pluriel anglais' => ['name_en_plural', 'sac de maïs'],
]);

test('unicité : le témoin, un nom vraiment autre passe', function () {
    ItemIcon::create(['item_name' => 'Sac de maïs', 'icon_ref' => '52']);

    $this->actingAs(iconsPageAdmin())
        ->post('/item-icons', ['item_name' => 'Sac de blé', 'icon_ref' => '60'])
        ->assertSessionHasNoErrors();

    expect(ItemIcon::count())->toBe(2);
});

test('unicité : une ligne peut être réenregistrée avec ses propres noms, casse et espaces changés', function () {
    $admin = iconsPageAdmin();
    $icon = ItemIcon::create(['item_name' => 'Sac de maïs', 'item_name_plural' => 'Sacs de maïs', 'icon_ref' => '52']);

    $this->actingAs($admin)
        ->patch("/item-icons/{$icon->id}", ['item_name' => 'sac de  maïs', 'item_name_plural' => 'Sacs de maïs', 'icon_ref' => '52'])
        ->assertSessionHasNoErrors();

    expect($icon->fresh()->item_name)->toBe('sac de  maïs');
});

test('unicité : l\'API admin applique la même règle', function () {
    iconsApiAdmin();
    ItemIcon::create(['item_name' => 'Sac de maïs', 'icon_ref' => '52']);

    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'SAC  DE MAIS', 'icon_ref' => '60'])
        ->assertStatus(422)->assertJsonValidationErrors(['item_name']);
});

test('foldName : la forme que la base confond', function () {
    expect(ItemIcon::foldName('  Sac   de MAÏS '))->toBe('sac de mais')
        ->and(ItemIcon::foldName('Pâté'))->toBe(ItemIcon::foldName('pate'))
        ->and(ItemIcon::foldName('Sac de blé'))->not->toBe(ItemIcon::foldName('Sac de maïs'));
});

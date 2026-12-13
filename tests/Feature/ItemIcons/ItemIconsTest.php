<?php

use App\Models\ItemIcon;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;

/*
|--------------------------------------------------------------------------
| Référentiel des icônes d'items
|--------------------------------------------------------------------------
| Trois surfaces : la page Blade (session, rôle admin), l'API JSON admin (Passport, rôle admin)
| et la lecture publique. Aucune image n'est stockée : seul l'ID Celsius l'est.
*/

function iconsAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

// ─── Modèle ──────────────────────────────────────────────────────────────────

test('l\'URL de l\'icône est construite à la volée sur le CDN de Celsius', function () {
    $icon = ItemIcon::create(['item_name' => 'Miches de pain', 'icon_ref' => 50]);

    expect($icon->iconUrl())->toBe('https://lesroyaumes.cdn.oxv.fr/images/items/item50.png');
});

test('la table ne stocke aucune URL ni image', function () {
    expect(Schema::getColumnListing('item_icons'))
        ->toEqualCanonicalizing(['id', 'item_name', 'item_name_plural', 'name_en', 'name_en_plural', 'icon_ref', 'created_at', 'updated_at']);
});

test('normalizeName ignore la casse et les espaces superflus, mais pas les accents', function () {
    expect(ItemIcon::normalizeName('  Miches   DE pain '))->toBe('miches de pain')
        ->and(ItemIcon::normalizeName('SACS DE MAÏS'))->toBe('sacs de maïs')
        ->and(ItemIcon::normalizeName('Mais'))->not->toBe(ItemIcon::normalizeName('Maïs'));
});

// ─── Lecture publique ────────────────────────────────────────────────────────

test('lecture publique : accessible sans authentification', function () {
    ItemIcon::create(['item_name' => 'Miches de pain', 'icon_ref' => 50]);

    $this->getJson('/api/v1/item-icons?names[]=Miches de pain')
        ->assertOk()
        ->assertExactJson(['success' => true, 'icons' => ['Miches de pain' => 50], 'icon_refs' => []]);
});

test('lecture publique : la clé est le nom DEMANDÉ, pas le nom enregistré', function () {
    ItemIcon::create(['item_name' => 'Miches de pain', 'icon_ref' => 50]);

    $this->getJson('/api/v1/item-icons?names[]=miches DE pain')
        ->assertOk()
        ->assertExactJson(['success' => true, 'icons' => ['miches DE pain' => 50], 'icon_refs' => []]);
});

test('lecture publique : les noms sans icône sont omis, et rien ne correspond → un objet vide', function () {
    ItemIcon::create(['item_name' => 'Miches de pain', 'icon_ref' => 50]);

    $mixed = $this->getJson('/api/v1/item-icons?names[]=Miches de pain&names[]=Inconnu')->assertOk();
    expect($mixed->json('icons'))->toBe(['Miches de pain' => 50]);

    // `{}` et non `[]` : le contenu brut doit être un objet JSON.
    $none = $this->getJson('/api/v1/item-icons?names[]=Inconnu')->assertOk();
    expect($none->getContent())->toContain('"icons":{}');
});

test('lecture publique : les accents comptent', function () {
    ItemIcon::create(['item_name' => 'Sacs de maïs', 'icon_ref' => 52]);

    $this->getJson('/api/v1/item-icons?names[]=Sacs de mais&names[]=Sacs de maïs')
        ->assertOk()
        ->assertExactJson(['success' => true, 'icons' => ['Sacs de maïs' => 52], 'icon_refs' => []]);
});

test('lecture publique : un nom répété ne sort qu\'une fois', function () {
    ItemIcon::create(['item_name' => 'Miches de pain', 'icon_ref' => 50]);

    $this->getJson('/api/v1/item-icons?names[]=Miches de pain&names[]=Miches de pain')
        ->assertOk()
        ->assertExactJson(['success' => true, 'icons' => ['Miches de pain' => 50], 'icon_refs' => []]);
});

test('lecture publique : cache de 24 h avec revalidation, comme le brief le demande', function () {
    ItemIcon::create(['item_name' => 'Miches de pain', 'icon_ref' => 50]);

    $cc = $this->getJson('/api/v1/item-icons?names[]=Miches de pain')->assertOk()->headers->get('Cache-Control');

    expect($cc)->toContain('public')
        ->toContain('max-age=86400')
        ->toContain('stale-while-revalidate=3600');

    // Une réponse d'erreur ne se met jamais en cache.
    $err = $this->getJson('/api/v1/item-icons')->assertStatus(422)->headers->get('Cache-Control');
    expect($err)->not->toContain('max-age=86400');
});

test('lecture publique : validation de la liste de noms', function () {
    $this->getJson('/api/v1/item-icons')->assertStatus(422)->assertJsonValidationErrors(['names']);

    $tooMany = http_build_query(['names' => array_map(fn ($i) => "Item {$i}", range(1, 201))]);
    $this->getJson("/api/v1/item-icons?{$tooMany}")->assertStatus(422)->assertJsonValidationErrors(['names']);

    $tooLong = http_build_query(['names' => [str_repeat('a', 151)]]);
    $this->getJson("/api/v1/item-icons?{$tooLong}")->assertStatus(422);
});

// ─── API JSON admin ──────────────────────────────────────────────────────────

test('API admin : 401 sans jeton, 403 pour un non-admin', function () {
    $this->getJson('/api/v1/admin/item-icons')->assertUnauthorized();
    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'X', 'icon_ref' => 1])->assertUnauthorized();

    Passport::actingAs(User::factory()->create());
    $this->getJson('/api/v1/admin/item-icons')->assertForbidden();
    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'X', 'icon_ref' => 1])->assertForbidden();
    expect(ItemIcon::count())->toBe(0);
});

test('API admin : un admin crée, liste, corrige et supprime', function () {
    Passport::actingAs(iconsAdmin());

    $created = $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Miches de pain', 'icon_ref' => 50])
        ->assertCreated()
        ->assertJsonPath('icon.icon_url', 'https://lesroyaumes.cdn.oxv.fr/images/items/item50.png');
    $id = $created->json('icon.id');

    $this->getJson('/api/v1/admin/item-icons?search=pain')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('icons.0.item_name', 'Miches de pain');
    $this->getJson('/api/v1/admin/item-icons?search=zzz')->assertOk()->assertJsonPath('meta.total', 0);

    $this->putJson("/api/v1/admin/item-icons/{$id}", ['icon_ref' => 51])
        ->assertOk()
        ->assertJsonPath('icon.icon_ref', '51');
    expect(ItemIcon::find($id)->icon_ref)->toBe('51');

    $this->deleteJson("/api/v1/admin/item-icons/{$id}")->assertOk();
    expect(ItemIcon::count())->toBe(0);
});

test('API admin : doublons et valeurs invalides refusés', function () {
    Passport::actingAs(iconsAdmin());
    ItemIcon::create(['item_name' => 'Miches de pain', 'icon_ref' => 50]);

    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Miches de pain', 'icon_ref' => 51])
        ->assertStatus(422)->assertJsonValidationErrors(['item_name']);
    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Autre', 'icon_ref' => 0])
        ->assertStatus(422)->assertJsonValidationErrors(['icon_ref']);
    $this->postJson('/api/v1/admin/item-icons', ['item_name' => '', 'icon_ref' => 'a b'])
        ->assertStatus(422)->assertJsonValidationErrors(['item_name', 'icon_ref']);
    expect(ItemIcon::count())->toBe(1);
});

test('API admin : deux items peuvent partager la même icône (13/12/2026)', function () {
    Passport::actingAs(iconsAdmin());
    $a = ItemIcon::create(['item_name' => 'A', 'icon_ref' => '1']);
    ItemIcon::create(['item_name' => 'B', 'icon_ref' => '2']);

    $this->putJson("/api/v1/admin/item-icons/{$a->id}", ['icon_ref' => 2])->assertOk();
    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'C', 'icon_ref' => 2])->assertCreated();
    expect(ItemIcon::where('icon_ref', '2')->count())->toBe(3);
});

// ─── Page Blade admin ────────────────────────────────────────────────────────

test('page admin : invité redirigé, non-admin refusé', function () {
    $this->get('/item-icons')->assertRedirect('/login');

    $this->actingAs(User::factory()->create())->get('/item-icons')->assertForbidden();
});

test('page admin : la liste, la mention de propriété Celsius et le lien du menu s\'affichent', function () {
    ItemIcon::create(['item_name' => 'Miches de pain', 'icon_ref' => 50]);

    $this->actingAs(iconsAdmin())->get('/item-icons')
        ->assertOk()
        ->assertSee('Miches de pain')
        ->assertSee('item50.png')
        ->assertSee('propriété de Celsius Online');
});

test('page admin : un admin associe, corrige et retire une icône', function () {
    $admin = iconsAdmin();

    $this->actingAs($admin)
        ->post('/item-icons', ['item_name' => 'Miches de pain', 'icon_ref' => 50])
        ->assertSessionHas('status', __('item_icons.created'));
    $icon = ItemIcon::firstOrFail();

    $this->actingAs($admin)
        ->patch("/item-icons/{$icon->id}", ['icon_ref' => 51])
        ->assertSessionHas('status', __('item_icons.updated'));
    expect($icon->fresh()->icon_ref)->toBe('51');

    $this->actingAs($admin)
        ->delete("/item-icons/{$icon->id}")
        ->assertSessionHas('status', __('item_icons.deleted'));
    expect(ItemIcon::count())->toBe(0);
});

test('page admin : doublon refusé avec message d\'erreur', function () {
    $admin = iconsAdmin();
    ItemIcon::create(['item_name' => 'Miches de pain', 'icon_ref' => 50]);

    $this->actingAs($admin)
        ->post('/item-icons', ['item_name' => 'Miches de pain', 'icon_ref' => 51])
        ->assertSessionHasErrors(['item_name']);
    expect(ItemIcon::count())->toBe(1);
});

test('page admin : la recherche filtre la liste', function () {
    ItemIcon::create(['item_name' => 'Miches de pain', 'icon_ref' => 50]);
    ItemIcon::create(['item_name' => 'Sacs de maïs', 'icon_ref' => 52]);

    $this->actingAs(iconsAdmin())->get('/item-icons?search=maïs')
        ->assertOk()
        ->assertSee('Sacs de maïs')
        ->assertDontSee('Miches de pain');
});

// ─── Singulier et pluriel (décision de Greg, 16/11/2026) ─────────────────────

test('lecture publique : une ligne se retrouve sous son singulier ET sous son pluriel', function () {
    ItemIcon::create(['item_name' => 'Kilo de minerai de fer', 'item_name_plural' => 'Kilos de minerai de fer', 'icon_ref' => 76]);

    $this->getJson('/api/v1/item-icons?'.http_build_query(['names' => ['Kilo de minerai de fer', 'Kilos de minerai de fer', 'kilos DE minerai de  fer']]))
        ->assertOk()
        ->assertExactJson(['success' => true, 'icons' => [
            'Kilo de minerai de fer' => 76,
            'Kilos de minerai de fer' => 76,
            'kilos DE minerai de  fer' => 76,
        ], 'icon_refs' => []]);
});

test('lecture publique : sans pluriel déclaré, seul le singulier correspond', function () {
    ItemIcon::create(['item_name' => 'Kilo de minerai de fer', 'icon_ref' => 76]);

    $this->getJson('/api/v1/item-icons?'.http_build_query(['names' => ['Kilos de minerai de fer']]))
        ->assertOk()
        ->assertExactJson(['success' => true, 'icons' => [], 'icon_refs' => []]);
});

test('API admin : le pluriel se saisit à la création, se corrige et se retire', function () {
    Passport::actingAs(iconsAdmin());

    $id = $this->postJson('/api/v1/admin/item-icons', [
        'item_name' => 'Kilo de minerai de fer', 'item_name_plural' => 'Kilos de minerai de fer', 'icon_ref' => 76,
    ])->assertCreated()->assertJsonPath('icon.item_name_plural', 'Kilos de minerai de fer')->json('icon.id');

    $this->putJson("/api/v1/admin/item-icons/{$id}", ['icon_ref' => 76, 'item_name_plural' => 'Kilos de fer'])
        ->assertOk()->assertJsonPath('icon.item_name_plural', 'Kilos de fer');

    // Absent = inchangé.
    $this->putJson("/api/v1/admin/item-icons/{$id}", ['icon_ref' => 76])
        ->assertOk()->assertJsonPath('icon.item_name_plural', 'Kilos de fer');

    // Vide = retiré.
    $this->putJson("/api/v1/admin/item-icons/{$id}", ['icon_ref' => 76, 'item_name_plural' => ''])
        ->assertOk()->assertJsonPath('icon.item_name_plural', null);
    expect(ItemIcon::find($id)->item_name_plural)->toBeNull();
});

test('un nom — singulier OU pluriel — n\'appartient qu\'à un seul item', function () {
    Passport::actingAs(iconsAdmin());
    $a = ItemIcon::create(['item_name' => 'Kilo de minerai de fer', 'item_name_plural' => 'Kilos de minerai de fer', 'icon_ref' => 76]);

    // Le pluriel d'un nouvel item ne peut pas reprendre le singulier ni le pluriel d'un autre.
    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Autre', 'item_name_plural' => 'Kilo de minerai de fer', 'icon_ref' => 1])
        ->assertStatus(422)->assertJsonValidationErrors(['item_name_plural']);
    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Autre', 'item_name_plural' => 'Kilos de minerai de fer', 'icon_ref' => 1])
        ->assertStatus(422)->assertJsonValidationErrors(['item_name_plural']);
    // Le singulier d'un nouvel item ne peut pas reprendre le pluriel d'un autre.
    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Kilos de minerai de fer', 'icon_ref' => 1])
        ->assertStatus(422)->assertJsonValidationErrors(['item_name']);

    // Corriger le pluriel vers le nom d'un autre item est refusé, vers le sien est permis.
    $b = ItemIcon::create(['item_name' => 'Sac de maïs', 'icon_ref' => 2]);
    $this->putJson("/api/v1/admin/item-icons/{$b->id}", ['icon_ref' => 2, 'item_name_plural' => 'Kilo de minerai de fer'])
        ->assertStatus(422)->assertJsonValidationErrors(['item_name_plural']);
    $this->putJson("/api/v1/admin/item-icons/{$a->id}", ['icon_ref' => 76, 'item_name_plural' => 'Kilos de minerai de fer'])->assertOk();

    expect(ItemIcon::count())->toBe(2);
});

test('le pluriel doit différer du singulier', function () {
    Passport::actingAs(iconsAdmin());

    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Fer', 'item_name_plural' => ' fer ', 'icon_ref' => 3])
        ->assertStatus(422)->assertJsonValidationErrors(['item_name_plural']);
    expect(ItemIcon::count())->toBe(0);
});

test('page admin : le pluriel s\'associe, s\'affiche, se retrouve par la recherche et se corrige', function () {
    $admin = iconsAdmin();

    $this->actingAs($admin)
        ->post('/item-icons', ['item_name' => 'Kilo de minerai de fer', 'item_name_plural' => 'Kilos de minerai de fer', 'icon_ref' => 76])
        ->assertSessionHas('status', __('item_icons.created'));
    $icon = ItemIcon::firstOrFail();
    expect($icon->item_name_plural)->toBe('Kilos de minerai de fer');

    $this->actingAs($admin)->get('/item-icons?search=Kilos')
        ->assertOk()
        ->assertSee('Kilo de minerai de fer')
        ->assertSee('Kilos de minerai de fer');

    $this->actingAs($admin)
        ->patch("/item-icons/{$icon->id}", ['icon_ref' => 76, 'item_name_plural' => ''])
        ->assertSessionHas('status', __('item_icons.updated'));
    expect($icon->fresh()->item_name_plural)->toBeNull();

    // Un pluriel qui reprend le nom d'un autre item est refusé avec un message.
    ItemIcon::create(['item_name' => 'Sac de maïs', 'icon_ref' => 2]);
    $this->actingAs($admin)
        ->patch("/item-icons/{$icon->id}", ['icon_ref' => 76, 'item_name_plural' => 'Sac de maïs'])
        ->assertSessionHasErrors(['item_name_plural']);
});

test('le singulier se corrige après l\'enregistrement, avec les mêmes garde-fous', function () {
    Passport::actingAs(iconsAdmin());
    $a = ItemIcon::create(['item_name' => 'Kilo de minerai de fr', 'item_name_plural' => 'Kilos de minerai de fer', 'icon_ref' => 76]);
    ItemIcon::create(['item_name' => 'Sac de maïs', 'item_name_plural' => 'Sacs de maïs', 'icon_ref' => 2]);

    // Faute de frappe corrigée ; le pluriel (absent de la requête) reste en place.
    $this->putJson("/api/v1/admin/item-icons/{$a->id}", ['icon_ref' => 76, 'item_name' => 'Kilo de minerai de fer'])
        ->assertOk()
        ->assertJsonPath('icon.item_name', 'Kilo de minerai de fer')
        ->assertJsonPath('icon.item_name_plural', 'Kilos de minerai de fer');

    // Absent = inchangé (le contrat d'avant : seul l'ID est envoyé).
    $this->putJson("/api/v1/admin/item-icons/{$a->id}", ['icon_ref' => 76])
        ->assertOk()->assertJsonPath('icon.item_name', 'Kilo de minerai de fer');

    // Pris par un autre item (son singulier ou son pluriel) : refusé. Vide : refusé.
    foreach (['Sac de maïs', 'Sacs de maïs', ''] as $taken) {
        $this->putJson("/api/v1/admin/item-icons/{$a->id}", ['icon_ref' => 76, 'item_name' => $taken])
            ->assertStatus(422)->assertJsonValidationErrors(['item_name']);
    }
    // Il ne peut pas non plus devenir égal au pluriel déjà enregistré de la même ligne…
    $this->putJson("/api/v1/admin/item-icons/{$a->id}", ['icon_ref' => 76, 'item_name' => 'Kilos de minerai de fer'])
        ->assertStatus(422)->assertJsonValidationErrors(['item_name']);
    // …ni le pluriel devenir égal au nouveau singulier envoyé dans la même requête.
    $this->putJson("/api/v1/admin/item-icons/{$a->id}", ['icon_ref' => 76, 'item_name' => 'Fer brut', 'item_name_plural' => 'Fer brut'])
        ->assertStatus(422)->assertJsonValidationErrors(['item_name_plural']);

    expect($a->fresh()->item_name)->toBe('Kilo de minerai de fer');

    // La lecture publique suit la correction.
    $this->getJson('/api/v1/item-icons?'.http_build_query(['names' => ['Kilo de minerai de fer', 'Kilo de minerai de fr']]))
        ->assertExactJson(['success' => true, 'icons' => ['Kilo de minerai de fer' => 76], 'icon_refs' => []]);
});

test('page admin : le singulier se corrige depuis le formulaire de modification', function () {
    $admin = iconsAdmin();
    $icon = ItemIcon::create(['item_name' => 'Kilo de minerai de fr', 'item_name_plural' => 'Kilos de minerai de fer', 'icon_ref' => 76]);
    ItemIcon::create(['item_name' => 'Sac de maïs', 'icon_ref' => 2]);

    $this->actingAs($admin)->get('/item-icons')
        ->assertOk()->assertSee('name="item_name"', false);

    $this->actingAs($admin)
        ->patch("/item-icons/{$icon->id}", ['item_name' => 'Kilo de minerai de fer', 'item_name_plural' => 'Kilos de minerai de fer', 'icon_ref' => 76])
        ->assertSessionHas('status', __('item_icons.updated'));
    expect($icon->fresh()->item_name)->toBe('Kilo de minerai de fer');

    $this->actingAs($admin)
        ->patch("/item-icons/{$icon->id}", ['item_name' => 'Sac de maïs', 'item_name_plural' => 'Kilos de minerai de fer', 'icon_ref' => 76])
        ->assertSessionHasErrors(['item_name']);
    expect($icon->fresh()->item_name)->toBe('Kilo de minerai de fer');
});

// ─── Référence ou adresse, noms anglais (décisions de Greg, 13/12/2026) ──────

test('API admin : l\'image se donne par son adresse complète ou par sa référence, et seule la référence est rangée', function (string|int $sent, string $stored) {
    Passport::actingAs(iconsAdmin());

    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Cape', 'icon_ref' => $sent])
        ->assertCreated()
        ->assertJsonPath('icon.icon_ref', $stored)
        ->assertJsonPath('icon.icon_url', "https://lesroyaumes.cdn.oxv.fr/images/items/item{$stored}.png");
    expect(ItemIcon::firstOrFail()->icon_ref)->toBe($stored);
})->with([
    'adresse à numéro' => ['https://lesroyaumes.cdn.oxv.fr/images/items/item1089.png', '1089'],
    'adresse à variante' => ['https://lesroyaumes.cdn.oxv.fr/images/items/item1089_2.png', '1089_2'],
    'adresse sans numéro' => ['https://lesroyaumes.cdn.oxv.fr/images/items/itemPainDEpice.png', 'PainDEpice'],
    'référence à variante' => ['1089_2', '1089_2'],
    'entier' => [50, '50'],
]);

test('API admin : une adresse hors du CDN ou une référence mal formée est refusée, rien n\'est rangé', function (string $sent) {
    Passport::actingAs(iconsAdmin());

    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Cape', 'icon_ref' => $sent])
        ->assertStatus(422)->assertJsonValidationErrors(['icon_ref']);
    expect(ItemIcon::count())->toBe(0);

    // Témoin : la même requête avec une référence admise passe.
    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Cape', 'icon_ref' => '1089_2'])->assertCreated();
})->with('références refusées');

test('page admin : une adresse hors du CDN ou une référence mal formée est refusée avec un message', function (string $sent) {
    $admin = iconsAdmin();

    $this->actingAs($admin)
        ->post('/item-icons', ['item_name' => 'Cape', 'icon_ref' => $sent])
        ->assertSessionHasErrors(['icon_ref' => __('item_icons.icon_ref_invalid')]);
    expect(ItemIcon::count())->toBe(0);

    $this->actingAs($admin)
        ->post('/item-icons', ['item_name' => 'Cape', 'icon_ref' => '1089_2'])
        ->assertSessionHas('status', __('item_icons.created'));
})->with('références refusées');

dataset('références refusées', [
    'autre hôte' => ['https://exemple.test/images/items/item50.png'],
    'http' => ['http://lesroyaumes.cdn.oxv.fr/images/items/item50.png'],
    'paramètre' => ['https://lesroyaumes.cdn.oxv.fr/images/items/item50.png?x=1'],
    'zéro en tête' => ['050'],
    'variante vide' => ['1089_'],
    'chiffre puis lettres' => ['12ab'],
    'balise' => ['50[/img]'],
    'espace' => ['Pain d epice'],
]);

test('page admin : une adresse complète collée à l\'ajout et à la modification est rangée en référence', function () {
    $admin = iconsAdmin();

    $this->actingAs($admin)
        ->post('/item-icons', ['item_name' => 'Pain d\'épices', 'icon_ref' => 'https://lesroyaumes.cdn.oxv.fr/images/items/itemPainDEpice.png'])
        ->assertSessionHas('status', __('item_icons.created'));
    $icon = ItemIcon::firstOrFail();
    expect($icon->icon_ref)->toBe('PainDEpice');

    $this->actingAs($admin)->get('/item-icons')
        ->assertOk()
        ->assertSee('itemPainDEpice.png')
        ->assertSee('name="icon_ref"', false);

    $this->actingAs($admin)
        ->patch("/item-icons/{$icon->id}", ['icon_ref' => 'https://lesroyaumes.cdn.oxv.fr/images/items/item1089_2.png'])
        ->assertSessionHas('status', __('item_icons.updated'));
    expect($icon->fresh()->icon_ref)->toBe('1089_2')
        ->and($icon->fresh()->item_name)->toBe('Pain d\'épices');
});

test('API admin : les deux noms anglais se saisissent, se corrigent et se retirent', function () {
    Passport::actingAs(iconsAdmin());

    $id = $this->postJson('/api/v1/admin/item-icons', [
        'item_name' => 'Miche de pain', 'item_name_plural' => 'Miches de pain',
        'name_en' => 'Loaf of bread', 'name_en_plural' => 'Loaves of bread', 'icon_ref' => 50,
    ])->assertCreated()
        ->assertJsonPath('icon.name_en', 'Loaf of bread')
        ->assertJsonPath('icon.name_en_plural', 'Loaves of bread')
        ->json('icon.id');

    // Absent = inchangé ; vide = retiré.
    $this->putJson("/api/v1/admin/item-icons/{$id}", ['icon_ref' => 50])
        ->assertOk()->assertJsonPath('icon.name_en', 'Loaf of bread');
    $this->putJson("/api/v1/admin/item-icons/{$id}", ['icon_ref' => 50, 'name_en_plural' => ''])
        ->assertOk()->assertJsonPath('icon.name_en_plural', null)->assertJsonPath('icon.name_en', 'Loaf of bread');
});

test('un nom n\'appartient qu\'à une ligne, toutes langues confondues', function () {
    Passport::actingAs(iconsAdmin());
    ItemIcon::create([
        'item_name' => 'Miche de pain', 'item_name_plural' => 'Miches de pain',
        'name_en' => 'Loaf of bread', 'name_en_plural' => 'Loaves of bread', 'icon_ref' => '50',
    ]);

    // Chacun des quatre noms de la ligne est refusé dans chacune des quatre colonnes d'une autre ligne.
    foreach (['Miche de pain', 'Miches de pain', 'Loaf of bread', 'Loaves of bread'] as $taken) {
        foreach (['item_name', 'item_name_plural', 'name_en', 'name_en_plural'] as $column) {
            $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Autre', 'icon_ref' => 2, $column => $taken])
                ->assertStatus(422)->assertJsonValidationErrors([$column]);
        }
    }
    expect(ItemIcon::count())->toBe(1);

    // Témoin : des noms libres passent.
    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Autre', 'name_en' => 'Other', 'icon_ref' => 2])->assertCreated();
});

test('noms anglais : le pluriel diffère du singulier, et un nom anglais identique à un nom français de la même ligne est refusé', function () {
    Passport::actingAs(iconsAdmin());

    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Fer', 'name_en' => 'Iron', 'name_en_plural' => ' iron ', 'icon_ref' => 3])
        ->assertStatus(422)->assertJsonValidationErrors(['name_en_plural']);

    // « Orange » dans les deux langues : inutile, le nom français suffit (Greg, 13/12/2026).
    $response = $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Orange', 'name_en' => 'orange', 'icon_ref' => 4])
        ->assertStatus(422)->assertJsonValidationErrors(['name_en']);
    expect($response->json('errors.name_en.0'))->toBe(__('item_icons.en_same_as_fr'));
    $this->postJson('/api/v1/admin/item-icons', ['item_name' => 'Orange', 'item_name_plural' => 'Oranges', 'name_en_plural' => 'Oranges', 'icon_ref' => 4])
        ->assertStatus(422)->assertJsonValidationErrors(['name_en_plural']);
    expect(ItemIcon::count())->toBe(0);

    // À la correction : le nom anglais envoyé se compare au nom français ENREGISTRÉ.
    $icon = ItemIcon::create(['item_name' => 'Orange', 'item_name_plural' => 'Oranges', 'icon_ref' => '4']);
    $this->putJson("/api/v1/admin/item-icons/{$icon->id}", ['icon_ref' => 4, 'name_en' => 'Oranges'])
        ->assertStatus(422)->assertJsonValidationErrors(['name_en']);
    $this->putJson("/api/v1/admin/item-icons/{$icon->id}", ['icon_ref' => 4, 'name_en' => 'Orange fruit'])->assertOk();
});

test('noms anglais : dans l\'autre sens, un nom français corrigé ne rejoint pas un nom anglais enregistré de la même ligne', function () {
    $admin = iconsAdmin();
    Passport::actingAs($admin);
    $icon = ItemIcon::create([
        'item_name' => 'Miche de pain', 'item_name_plural' => 'Miches de pain',
        'name_en' => 'Loaf', 'name_en_plural' => 'Loaves', 'icon_ref' => '50',
    ]);

    foreach (['item_name', 'item_name_plural'] as $column) {
        foreach (['Loaf', ' loaves '] as $english) {
            $response = $this->putJson("/api/v1/admin/item-icons/{$icon->id}", ['icon_ref' => 50, $column => $english])
                ->assertStatus(422)->assertJsonValidationErrors([$column]);
            expect($response->json("errors.{$column}.0"))->toBe(__('item_icons.en_same_as_fr'));
        }
    }
    expect($icon->fresh()->only(['item_name', 'item_name_plural']))
        ->toBe(['item_name' => 'Miche de pain', 'item_name_plural' => 'Miches de pain']);

    // Les deux envoyés ensemble : l'erreur se lit sur le nom anglais.
    $this->putJson("/api/v1/admin/item-icons/{$icon->id}", ['icon_ref' => 50, 'item_name_plural' => 'Pains', 'name_en' => 'Pains'])
        ->assertStatus(422)->assertJsonValidationErrors(['name_en']);

    // Témoin : un nom français libre passe, les noms anglais restent.
    $this->putJson("/api/v1/admin/item-icons/{$icon->id}", ['icon_ref' => 50, 'item_name_plural' => 'Miches de bon pain'])
        ->assertOk()->assertJsonPath('icon.name_en', 'Loaf');
});

// ─── Garde-fous de la vue ────────────────────────────────────────────────────

test('la vue n\'injecte aucune chaîne française à apostrophe dans un JavaScript entre guillemets simples', function () {
    // Régression du 13/11/2026 : « Retirer l'icône… » rompait le `confirm('…')` une fois l'entité
    // décodée par le navigateur ; l'événement ne se compilait pas et la suppression partait sans
    // confirmation. Les deux chaînes passent par @js().
    ItemIcon::create(['item_name' => 'Miches de pain', 'icon_ref' => 50]);

    $html = $this->actingAs(iconsAdmin())->get('/item-icons')->assertOk()->getContent();

    expect($html)
        // L'apostrophe est échappée en ' dans le JavaScript…
        ->toContain("confirm('Retirer l\\u0027")
        // Laravel 13 : Js::from garde les accents tels quels (JSON_UNESCAPED_UNICODE, guide de mise à jour) — « ç » n'est plus
        // écrit \\u00e7, l'apostrophe reste, elle, échappée : c'est elle que ce garde-fou protège.
        ->toContain('Aperçu de l\\u0027ic')
        // …et jamais brute ni en entité (qui redeviendrait une apostrophe dans l'attribut).
        ->not->toContain("Retirer l'icône")
        ->not->toContain('Retirer l&#039;')
        ->not->toContain('Aperçu de l&#039;');
});

test('l\'URL du CDN vit à un seul endroit : la constante du modèle', function () {
    $view = file_get_contents(dirname(__DIR__, 3).'/resources/views/item-icons/index.blade.php');

    expect($view)->not->toContain('lesroyaumes.cdn.oxv.fr')
        ->and($view)->toContain('ItemIcon::CDN_URL_PATTERN');
});

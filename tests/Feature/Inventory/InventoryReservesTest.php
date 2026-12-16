<?php

use App\Models\CharacterInventoryReserve;
use App\Models\CityInventoryReserve;
use App\Models\CityInventorySnapshot;
use App\Models\ProvinceInventoryReserve;
use App\Models\ProvinceInventorySnapshot;
use App\Services\AccountExport;
use App\Support\InventoryReserveDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;

/*
| Réserves du Bilan des stocks (16/12/2026), aux trois niveaux : personnage (lui seul), ville (le maire), province (le commissaire au commerce
| écrit, le dirigeant lit). Contenu chiffré, aucun auteur enregistré, aucune suppression, écriture à version. Le registre des stocks copie les
| réserves actives pour le jour même, et garde celles que le titulaire note pour une date passée.
|
| Le serveur ne connaît pas le stock : « pas plus que l'inventaire affiché » se contrôle à l'écran (tests du frontend).
*/

beforeEach(function () {
    $this->map = mandateMap();
    atGameTime('2026-05-03 12:00');
    $this->mayor = mandatePlayer($this->map['cityA'], ['pseudo' => 'Maire']);
    approvedMayor($this->mayor, $this->map['cityA'], '2026-05-01');
    $this->commerce = mandatePlayer($this->map['cityB'], ['pseudo' => 'Marchand']);
    $this->comte = mandatePlayer($this->map['cityB'], ['pseudo' => 'Comte']);
    approvedCouncil($this->commerce, $this->map['provinceA'], '2026-05-01', '2026-05-03', 'commissaire_commerce');
    approvedCouncil($this->comte, $this->map['provinceA'], '2026-05-01', '2026-05-03', 'leader');
    $this->plain = mandatePlayer($this->map['cityA'], ['pseudo' => 'Passant']);
    atGameTime('2026-05-10 12:00');
});

afterEach(fn () => Carbon::setTestNow());

function resUrl($character, string $level, ?int $id = null): string
{
    return "/api/v1/characters/{$character->id}/inventory-reserves/{$level}".($id ? "/{$id}" : '');
}

function resAs($character)
{
    Passport::actingAs($character->user);

    return test();
}

/** @return array<string, mixed> */
function army(int $bread = 200, array $more = []): array
{
    return ['name' => 'Armée', 'items' => [['name' => 'Miches de pain', 'quantity' => $bread]]] + $more;
}

const RES_INVENTORY = "Encombrement : 100\n596Miches de pain2980\n121Morceaux de viande605";

// ─── Droits ──────────────────────────────────────────────────────────────────

test('chacun écrit à son niveau : le personnage pour lui, le maire pour sa ville, le commissaire au commerce pour sa province', function () {
    foreach ([[$this->plain, 'personal'], [$this->mayor, 'city'], [$this->commerce, 'province']] as [$who, $level]) {
        resAs($who)->postJson(resUrl($who, $level), army())->assertCreated()
            ->assertJsonPath('can_write', true)->assertJsonCount(1, 'reserves')
            ->assertJsonPath('reserves.0.name', 'Armée')->assertJsonPath('reserves.0.active', true)->assertJsonPath('reserves.0.version', 1)
            ->assertJsonPath('reserves.0.items', [['name' => 'Miches de pain', 'quantity' => 200]]);
    }

    expect(CharacterInventoryReserve::sole()->character_id)->toBe($this->plain->id)
        ->and(CityInventoryReserve::sole()->city_id)->toBe($this->map['cityA']->id)
        ->and(ProvinceInventoryReserve::sole()->province_id)->toBe($this->map['provinceA']->id);
});

test('le dirigeant lit les réserves de sa province, désactivées comprises, et n\'écrit rien', function () {
    resAs($this->commerce)->postJson(resUrl($this->commerce, 'province'), army())->assertCreated();
    $id = ProvinceInventoryReserve::sole()->id;
    $this->putJson(resUrl($this->commerce, 'province', $id), army(200, ['active' => false, 'version' => 1]))->assertOk();

    resAs($this->comte)->getJson(resUrl($this->comte, 'province'))->assertOk()
        ->assertJsonPath('can_write', false)->assertJsonPath('reserves.0.name', 'Armée')->assertJsonPath('reserves.0.active', false);
    $this->postJson(resUrl($this->comte, 'province'), army())->assertForbidden()->assertJsonPath('code', 'reserve_province_not_authorized');
    $this->putJson(resUrl($this->comte, 'province', $id), army(1, ['active' => true, 'version' => 2]))->assertForbidden();

    expect(ProvinceInventoryReserve::sole()->active)->toBeFalse();
});

test('sans poste : ni lecture ni écriture ; un refus de ville parle du maire, un refus de province du commissaire au commerce', function () {
    resAs($this->plain)->getJson(resUrl($this->plain, 'city'))->assertForbidden();
    $this->getJson(resUrl($this->plain, 'province'))->assertForbidden()->assertJsonPath('code', 'province_not_reader');
    $city = $this->postJson(resUrl($this->plain, 'city'), army())->assertForbidden()->json('messages.fr');
    $province = $this->postJson(resUrl($this->plain, 'province'), army())->assertForbidden()->json('messages.fr');

    expect($city)->toContain('maire')->not->toContain('commissaire')
        ->and($province)->toContain('commissaire au commerce')->not->toContain('maire en fonction');
    expect(CityInventoryReserve::count() + ProvinceInventoryReserve::count())->toBe(0);
});

test('un personnage d\'un autre compte est introuvable, et sans jeton rien ne répond', function () {
    $this->getJson(resUrl($this->plain, 'personal'))->assertUnauthorized();
    resAs($this->mayor)->getJson(resUrl($this->plain, 'personal'))->assertNotFound();
    $this->postJson(resUrl($this->plain, 'personal'), army())->assertNotFound();
});

test('la réserve d\'un autre, ou d\'un autre niveau, est introuvable : jamais modifiée', function () {
    resAs($this->plain)->postJson(resUrl($this->plain, 'personal'), army())->assertCreated();
    $id = CharacterInventoryReserve::sole()->id;

    resAs($this->mayor)->putJson(resUrl($this->mayor, 'personal', $id), army(1, ['active' => true, 'version' => 1]))
        ->assertNotFound()->assertJsonPath('code', 'reserve_not_found');
    $this->putJson(resUrl($this->mayor, 'city', $id), army(1, ['active' => true, 'version' => 1]))->assertNotFound();

    expect(CharacterInventoryReserve::sole()->payload['items'][0]['quantity'])->toBe(200);
});

test('un mandat terminé ferme les réserves ; le successeur les retrouve toutes', function () {
    resAs($this->mayor)->postJson(resUrl($this->mayor, 'city'), army())->assertCreated();
    atGameTime('2026-08-01 12:00');
    $this->getJson(resUrl($this->mayor, 'city'))->assertForbidden()->assertJsonPath('code', 'reserve_city_not_authorized');

    $successor = mandatePlayer($this->map['cityA'], ['pseudo' => 'Successeur']);
    approvedMayor($successor, $this->map['cityA'], '2026-07-29');
    resAs($successor)->getJson(resUrl($successor, 'city'))->assertOk()->assertJsonPath('reserves.0.name', 'Armée')->assertJsonPath('can_write', true);
});

// ─── Écriture ────────────────────────────────────────────────────────────────

test('modifier, désactiver, réactiver : une version de plus à chaque écriture, la ligne reste', function () {
    resAs($this->plain)->postJson(resUrl($this->plain, 'personal'), army())->assertCreated();
    $url = resUrl($this->plain, 'personal', CharacterInventoryReserve::sole()->id);

    $this->putJson($url, ['name' => 'Guerre', 'items' => [['name' => 'Sacs de maïs', 'quantity' => 3]], 'active' => true, 'version' => 1])->assertOk()
        ->assertJsonPath('reserves.0.name', 'Guerre')->assertJsonPath('reserves.0.version', 2);
    $this->putJson($url, army(5, ['active' => false, 'version' => 2]))->assertOk()->assertJsonPath('reserves.0.active', false);
    $this->putJson($url, army(5, ['active' => true, 'version' => 3]))->assertOk()->assertJsonPath('reserves.0.active', true)->assertJsonPath('reserves.0.version', 4);

    expect(CharacterInventoryReserve::count())->toBe(1);
});

test('deux appareils, la même réserve : le second est refusé, rien n\'est écrasé, il reçoit la liste à jour', function () {
    resAs($this->plain)->postJson(resUrl($this->plain, 'personal'), army())->assertCreated();
    $url = resUrl($this->plain, 'personal', CharacterInventoryReserve::sole()->id);
    $this->putJson($url, army(100, ['active' => true, 'version' => 1]))->assertOk();

    $this->putJson($url, army(999, ['active' => true, 'version' => 1]))->assertStatus(409)
        ->assertJsonPath('code', 'reserve_version_conflict')
        ->assertJsonPath('current.reserves.0.items.0.quantity', 100)->assertJsonPath('current.reserves.0.version', 2);

    expect(CharacterInventoryReserve::sole()->payload['items'][0]['quantity'])->toBe(100);
});

test('deux appareils, deux réserves : les deux passent, et la seconde réponse porte les deux', function () {
    resAs($this->plain)->postJson(resUrl($this->plain, 'personal'), army(500))->assertCreated();
    $this->postJson(resUrl($this->plain, 'personal'), ['name' => 'Guerre'] + army(500))->assertCreated()->assertJsonCount(2, 'reserves');
});

test('aucune route ne supprime une réserve', function () {
    $methods = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route) => str_contains($route->uri(), 'inventory-reserves'))
        ->flatMap(fn ($route) => $route->methods())->unique()->sort()->values()->all();

    expect($methods)->toBe(['GET', 'HEAD', 'POST', 'PUT']);
});

test('une réserve mal remplie est refusée et rien n\'est écrit', function (array $body) {
    resAs($this->plain)->postJson(resUrl($this->plain, 'personal'), $body)->assertStatus(422)->assertJsonPath('codes.reserve', 'reserve_malformed');
    expect(CharacterInventoryReserve::count())->toBe(0);
})->with([
    'sans nom' => [['name' => ' ', 'items' => [['name' => 'Pain', 'quantity' => 1]]]],
    'nom trop long' => [['name' => str_repeat('a', 61), 'items' => [['name' => 'Pain', 'quantity' => 1]]]],
    'sans objet' => [['name' => 'Armée', 'items' => []]],
    'quantité nulle' => [['name' => 'Armée', 'items' => [['name' => 'Pain', 'quantity' => 0]]]],
    'quantité négative' => [['name' => 'Armée', 'items' => [['name' => 'Pain', 'quantity' => -3]]]],
    'quantité à virgule' => [['name' => 'Armée', 'items' => [['name' => 'Pain', 'quantity' => 1.5]]]],
    'quantité en texte' => [['name' => 'Armée', 'items' => [['name' => 'Pain', 'quantity' => '4']]]],
    'objet sans nom' => [['name' => 'Armée', 'items' => [['quantity' => 4]]]],
    'le même objet deux fois' => [['name' => 'Armée', 'items' => [['name' => 'Pain', 'quantity' => 1], ['name' => 'Pain', 'quantity' => 2]]]],
]);

test('les bornes : 300 objets par réserve, 20 réserves actives, 200 en tout ; une désactivée libère une place, pas au total', function () {
    $items = fn (int $n) => array_map(fn ($i) => ['name' => "Objet $i", 'quantity' => 1], range(1, $n));
    resAs($this->plain)->postJson(resUrl($this->plain, 'personal'), ['name' => 'Trop', 'items' => $items(301)])->assertStatus(422)->assertJsonPath('codes.reserve', 'document_too_many');
    $this->postJson(resUrl($this->plain, 'personal'), ['name' => 'Juste', 'items' => $items(300)])->assertCreated();

    foreach (range(2, 20) as $i) {
        CharacterInventoryReserve::create(['character_id' => $this->plain->id, 'payload' => army()]);
    }
    $this->postJson(resUrl($this->plain, 'personal'), army())->assertStatus(422)->assertJsonPath('codes.reserve', 'reserve_too_many')
        ->assertJsonPath('messages.reserve.fr', 'Trop de réserves à ce niveau (au plus 20).');

    $first = CharacterInventoryReserve::query()->orderBy('id')->first();
    $this->putJson(resUrl($this->plain, 'personal', $first->id), army(1, ['active' => false, 'version' => 1]))->assertOk();
    $this->postJson(resUrl($this->plain, 'personal'), army())->assertCreated();
    // Vingt actives de nouveau : la première ne se réactive plus, mais se modifie.
    $this->putJson(resUrl($this->plain, 'personal', $first->id), army(1, ['active' => true, 'version' => 2]))->assertStatus(422)->assertJsonPath('codes.reserve', 'reserve_too_many');
    $this->putJson(resUrl($this->plain, 'personal', $first->id), army(2, ['active' => false, 'version' => 2]))->assertOk();

    CharacterInventoryReserve::query()->update(['active' => false]);
    foreach (range(CharacterInventoryReserve::count() + 1, InventoryReserveDocument::MAX_TOTAL) as $i) {
        CharacterInventoryReserve::create(['character_id' => $this->plain->id, 'payload' => army(), 'active' => false]);
    }
    $this->postJson(resUrl($this->plain, 'personal'), army())->assertStatus(422)->assertJsonPath('messages.reserve.fr', 'Trop de réserves à ce niveau (au plus 200).');
});

// ─── Vie privée ──────────────────────────────────────────────────────────────

test('nom, objets et quantités sont illisibles en base, et aucune colonne ne dit qui a écrit', function () {
    resAs($this->commerce)->postJson(resUrl($this->commerce, 'province'), army(4321))->assertCreated();
    $raw = json_encode(DB::table('province_inventory_reserves')->first());

    expect($raw)->not->toContain('Arm')->not->toContain('pain')->not->toContain('4321');
    foreach (['city' => 'city_id', 'province' => 'province_id'] as $level => $owner) {
        expect(Schema::getColumnListing("{$level}_inventory_reserves"))->toEqualCanonicalizing(['id', $owner, 'payload', 'active', 'version', 'created_at', 'updated_at']);
    }
});

test('les réserves du personnage disparaissent avec lui ; celles de la ville restent', function () {
    resAs($this->mayor)->postJson(resUrl($this->mayor, 'personal'), army())->assertCreated();
    $this->postJson(resUrl($this->mayor, 'city'), army())->assertCreated();
    $this->mayor->delete();

    expect(CharacterInventoryReserve::count())->toBe(0)->and(CityInventoryReserve::count())->toBe(1);
});

test('l\'export du compte porte les réserves du personnage, jamais celles de la ville', function () {
    resAs($this->mayor)->postJson(resUrl($this->mayor, 'personal'), army(7))->assertCreated();
    $this->postJson(resUrl($this->mayor, 'city'), ['name' => 'Réserve municipale'] + army())->assertCreated();

    $export = app(AccountExport::class)->build($this->mayor->user->fresh());
    expect($export['inventory_reserves'])->toHaveCount(1)
        ->and($export['inventory_reserves'][0])->toMatchArray(['character' => 'Maire', 'name' => 'Armée', 'items' => [['name' => 'Miches de pain', 'quantity' => 7]], 'active' => true])
        ->and(json_encode($export, JSON_UNESCAPED_UNICODE))->not->toContain('Réserve municipale');
});

test('le serveur annonce les réserves avec les niveaux d\'inventaire', function () {
    resAs($this->plain)->getJson("/api/v1/characters/{$this->plain->id}/inventory-scopes")->assertOk()->assertJsonPath('reserves', true);
});

// ─── Registre des stocks ─────────────────────────────────────────────────────

function provinceRegistry($character): string
{
    return "/api/v1/characters/{$character->id}/inventory/province";
}

test('une inscription du jour garde une copie des réserves actives, chiffrée ; une désactivée n\'y entre pas, un changement ultérieur non plus', function () {
    resAs($this->commerce)->postJson(resUrl($this->commerce, 'province'), army())->assertCreated();
    $this->postJson(resUrl($this->commerce, 'province'), ['name' => 'Vieille'] + army())->assertCreated();
    [$army, $old] = ProvinceInventoryReserve::query()->orderBy('id')->pluck('id')->all();
    $this->putJson(resUrl($this->commerce, 'province', $old), ['name' => 'Vieille'] + army(200, ['active' => false, 'version' => 1]))->assertOk();

    $this->postJson(provinceRegistry($this->commerce), ['raw' => RES_INVENTORY])->assertCreated();
    expect(DB::table('province_inventory_snapshots')->value('reserves'))->not->toContain('Arm');

    $this->putJson(resUrl($this->commerce, 'province', $army), army(1, ['active' => true, 'version' => 1]))->assertOk();
    resAs($this->comte)->getJson(provinceRegistry($this->comte))->assertOk()->assertJsonPath('snapshots.0.reserves', [army()]);
});

test('sans réserve active, l\'inscription dit « aucune » (liste vide) ; une ancienne inscription n\'en dit rien (null)', function () {
    ProvinceInventorySnapshot::create(['province_id' => $this->map['provinceA']->id, 'taken_on' => '2026-05-04', 'character_id' => null, 'office_key' => 'commissaire_commerce', 'payload' => 'x']);
    resAs($this->commerce)->postJson(provinceRegistry($this->commerce), ['raw' => RES_INVENTORY])->assertCreated();

    $this->getJson(provinceRegistry($this->commerce))->assertOk()->assertJsonPath('snapshots.0.reserves', [])->assertJsonPath('snapshots.1.reserves', null);
});

test('le même inventaire avec d\'autres réserves : 409 qui le dit, puis remplacement, l\'ancienne inscription garde les siennes', function () {
    resAs($this->commerce)->postJson(provinceRegistry($this->commerce), ['raw' => RES_INVENTORY])->assertCreated();
    $this->postJson(provinceRegistry($this->commerce), ['raw' => RES_INVENTORY])->assertOk()->assertJsonPath('unchanged', true);
    $this->postJson(resUrl($this->commerce, 'province'), army())->assertCreated();

    $this->postJson(provinceRegistry($this->commerce), ['raw' => RES_INVENTORY])->assertStatus(409)
        ->assertJsonPath('code', 'registry_reserves_need_confirmation')->assertJsonPath('existing.pseudo', 'Marchand');
    expect(ProvinceInventorySnapshot::count())->toBe(1);

    $this->postJson(provinceRegistry($this->commerce), ['raw' => RES_INVENTORY, 'confirm_replace' => true])->assertCreated();
    expect(ProvinceInventorySnapshot::whereNull('active')->sole()->reserves)->toBe([])
        ->and(ProvinceInventorySnapshot::where('active', true)->sole()->reserves)->toBe([army()]);
});

test('une inscription d\'avant les réserves, refaite sans réserve, compte comme identique', function () {
    CityInventorySnapshot::create(['city_id' => $this->map['cityA']->id, 'taken_on' => '2026-05-10', 'character_id' => null, 'office_key' => 'mayor', 'payload' => RES_INVENTORY]);

    resAs($this->mayor)->postJson("/api/v1/characters/{$this->mayor->id}/inventory/city/registry", ['raw' => RES_INVENTORY])->assertOk()->assertJsonPath('unchanged', true);
    expect(CityInventorySnapshot::sole()->reserves)->toBeNull();
});

test('date passée : l\'inscription garde les réserves notées pour ce jour-là, les actuelles ne changent pas et n\'y entrent pas', function () {
    resAs($this->commerce)->postJson(resUrl($this->commerce, 'province'), army())->assertCreated();
    $noted = [['name' => 'Siège', 'items' => [['name' => 'Morceaux de viande', 'quantity' => 12]]]];

    $this->postJson(provinceRegistry($this->commerce), ['raw' => RES_INVENTORY, 'date' => '2026-05-05', 'reserves' => $noted])->assertCreated();
    $this->postJson(provinceRegistry($this->commerce), ['raw' => RES_INVENTORY, 'date' => '2026-05-06', 'reserves' => []])->assertCreated();

    $this->getJson(provinceRegistry($this->commerce))->assertOk()
        ->assertJsonPath('snapshots.0.reserves', [])->assertJsonPath('snapshots.1.reserves', $noted);
    expect(ProvinceInventoryReserve::sole()->payload)->toBe(army())->and(ProvinceInventoryReserve::sole()->version)->toBe(1);
});

test('date passée : une requête qui ne dit rien des réserves n\'efface pas celles de l\'inscription en place', function () {
    $url = provinceRegistry($this->commerce);
    resAs($this->commerce)->postJson($url, ['raw' => RES_INVENTORY, 'date' => '2026-05-05', 'reserves' => [army()]])->assertCreated();

    $this->postJson($url, ['raw' => RES_INVENTORY, 'date' => '2026-05-05'])->assertOk()->assertJsonPath('unchanged', true);
    $this->postJson($url, ['raw' => RES_INVENTORY, 'date' => '2026-05-05', 'reserves' => []])->assertStatus(409)->assertJsonPath('code', 'registry_reserves_need_confirmation');
    expect(ProvinceInventorySnapshot::sole()->reserves)->toBe([army()]);
});

test('date passée : corriger le texte sans rien dire des réserves les garde dans la nouvelle inscription', function () {
    $url = provinceRegistry($this->commerce);
    resAs($this->commerce)->postJson($url, ['raw' => RES_INVENTORY, 'date' => '2026-05-05', 'reserves' => [army()]])->assertCreated();

    $corrected = str_replace('596', '595', RES_INVENTORY);
    $this->postJson($url, ['raw' => $corrected, 'date' => '2026-05-05', 'confirm_replace' => true])->assertCreated();
    $this->getJson($url)->assertOk()->assertJsonCount(1, 'snapshots')
        ->assertJsonPath('snapshots.0.raw', $corrected)->assertJsonPath('snapshots.0.reserves', [army()]);

    // Une liste vide, elle, dit bien « aucune réserve ce jour-là ».
    $this->postJson($url, ['raw' => RES_INVENTORY, 'date' => '2026-05-05', 'reserves' => [], 'confirm_replace' => true])->assertCreated();
    $this->getJson($url)->assertJsonPath('snapshots.0.reserves', []);
});

test('une inscription d\'avant la prise de fonction ne se remplace pas, même pour ses seules réserves', function () {
    $url = provinceRegistry($this->commerce);
    resAs($this->commerce)->postJson($url, ['raw' => RES_INVENTORY, 'date' => '2026-04-28', 'reserves' => []])->assertCreated();
    $this->postJson($url, ['raw' => RES_INVENTORY, 'date' => '2026-04-28', 'reserves' => [army()], 'confirm_replace' => true])
        ->assertStatus(409)->assertJsonPath('code', 'registry_before_mandate_locked');

    expect(ProvinceInventorySnapshot::sole()->reserves)->toBe([]);
});

test('des réserves envoyées avec le jour même, ou mal remplies, sont refusées : rien n\'est inscrit', function () {
    $url = provinceRegistry($this->commerce);
    resAs($this->commerce)->postJson($url, ['raw' => RES_INVENTORY, 'reserves' => [army()]])->assertStatus(422);
    $this->postJson($url, ['raw' => RES_INVENTORY, 'date' => '2026-05-05', 'reserves' => [['name' => '', 'items' => []]]])->assertStatus(422)->assertJsonPath('codes.reserves', 'reserve_malformed');
    $this->postJson($url, ['raw' => RES_INVENTORY, 'date' => '2026-05-05', 'reserves' => array_fill(0, 21, army())])->assertStatus(422)->assertJsonPath('codes.reserves', 'reserve_too_many');

    expect(ProvinceInventorySnapshot::count())->toBe(0);
});

test('comparer deux listes : l\'ordre ne compte pas, une quantité, un nom ou un objet de plus compte', function () {
    $a = ['name' => 'A', 'items' => [['name' => 'x', 'quantity' => 1], ['name' => 'y', 'quantity' => 2]]];
    $aTurned = ['name' => 'A', 'items' => array_reverse($a['items'])];
    $b = ['name' => 'B', 'items' => [['name' => 'x', 'quantity' => 1]]];

    expect(InventoryReserveDocument::same([$a, $b], [$b, $aTurned]))->toBeTrue()
        ->and(InventoryReserveDocument::same(null, []))->toBeTrue()
        ->and(InventoryReserveDocument::same([$b], [['name' => 'B', 'items' => [['name' => 'x', 'quantity' => 2]]]]))->toBeFalse()
        ->and(InventoryReserveDocument::same([$b], [['name' => 'C'] + $b]))->toBeFalse()
        ->and(InventoryReserveDocument::same([$b], [$b, $b]))->toBeFalse();
});

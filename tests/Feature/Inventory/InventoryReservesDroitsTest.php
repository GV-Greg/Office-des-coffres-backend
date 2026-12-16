<?php

use App\Models\CharacterInventoryReserve;
use App\Models\CityInventoryReserve;
use App\Models\ProvinceInventoryReserve;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/*
| Qui lit, qui écrit, sur le serveur (réserves du Bilan des stocks). Le dirigeant de la province lit tout, désactivées comprises, avec
| `can_write: false` ; chacune de ses écritures est refusée par un 403 ET la base n'a pas bougé (octet pour octet).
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

function drUrl($character, string $level, ?int $id = null): string
{
    return "/api/v1/characters/{$character->id}/inventory-reserves/{$level}".($id ? "/{$id}" : '');
}

function drAs($character)
{
    Passport::actingAs($character->user);

    return test();
}

/** @return array<string, mixed> */
function drArmy(string $name = 'Armée', int $bread = 200, array $more = []): array
{
    return ['name' => $name, 'items' => [['name' => 'Miches de pain', 'quantity' => $bread]]] + $more;
}

/** Les lignes de réserves de la province, telles qu'en base (colonnes brutes, chiffrées comprises). */
function drProvinceRows(): array
{
    return DB::table('province_inventory_reserves')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
}

// ─── Le dirigeant ────────────────────────────────────────────────────────────

test('le dirigeant lit toutes les réserves de sa province, désactivées comprises, avec can_write faux', function () {
    drAs($this->commerce)->postJson(drUrl($this->commerce, 'province'), drArmy('Active'))->assertCreated();
    $this->postJson(drUrl($this->commerce, 'province'), drArmy('Éteinte'))->assertCreated();
    $off = ProvinceInventoryReserve::query()->where('id', '>', ProvinceInventoryReserve::query()->min('id'))->sole();
    $this->putJson(drUrl($this->commerce, 'province', $off->id), drArmy('Éteinte', 200, ['active' => false, 'version' => 1]))->assertOk();

    // Témoin : le commissaire écrit (can_write vrai).
    $this->getJson(drUrl($this->commerce, 'province'))->assertOk()->assertJsonPath('can_write', true);

    drAs($this->comte)->getJson(drUrl($this->comte, 'province'))->assertOk()
        ->assertJsonPath('can_write', false)->assertJsonCount(2, 'reserves')
        ->assertJsonPath('reserves.0.name', 'Active')->assertJsonPath('reserves.0.active', true)
        ->assertJsonPath('reserves.1.name', 'Éteinte')->assertJsonPath('reserves.1.active', false);
});

test('le dirigeant n\'écrit rien : créer, renommer, changer les quantités, désactiver, réactiver, chacun refusé par 403 et la base n\'a pas bougé', function () {
    drAs($this->commerce)->postJson(drUrl($this->commerce, 'province'), drArmy('Active'))->assertCreated();
    $this->postJson(drUrl($this->commerce, 'province'), drArmy('Éteinte'))->assertCreated();
    [$active, $off] = ProvinceInventoryReserve::query()->orderBy('id')->pluck('id')->all();
    $this->putJson(drUrl($this->commerce, 'province', $off), drArmy('Éteinte', 200, ['active' => false, 'version' => 1]))->assertOk();
    $before = drProvinceRows();
    expect($before)->toHaveCount(2);

    drAs($this->comte);
    $attempts = [
        'créer' => fn () => $this->postJson(drUrl($this->comte, 'province'), drArmy('Nouvelle')),
        'renommer' => fn () => $this->putJson(drUrl($this->comte, 'province', $active), drArmy('Autre nom', 200, ['active' => true, 'version' => 1])),
        'changer les quantités' => fn () => $this->putJson(drUrl($this->comte, 'province', $active), drArmy('Active', 1, ['active' => true, 'version' => 1])),
        'désactiver' => fn () => $this->putJson(drUrl($this->comte, 'province', $active), drArmy('Active', 200, ['active' => false, 'version' => 1])),
        'réactiver' => fn () => $this->putJson(drUrl($this->comte, 'province', $off), drArmy('Éteinte', 200, ['active' => true, 'version' => 2])),
    ];
    foreach ($attempts as $what => $attempt) {
        $attempt()->assertForbidden();
        expect(drProvinceRows())->toBe($before, "après « {$what} »");
    }

    // Témoin : les mêmes requêtes, par le commissaire au commerce, passent et changent la base.
    drAs($this->commerce);
    $this->putJson(drUrl($this->commerce, 'province', $active), drArmy('Active', 200, ['active' => false, 'version' => 1]))->assertOk();
    $this->putJson(drUrl($this->commerce, 'province', $off), drArmy('Éteinte', 200, ['active' => true, 'version' => 2]))->assertOk();
    $this->postJson(drUrl($this->commerce, 'province'), drArmy('Nouvelle'))->assertCreated();
    expect(drProvinceRows())->not->toBe($before)->toHaveCount(3);
});

test('le dirigeant, quand le commissaire écrit entre-temps, voit la nouvelle liste mais reste sans droit d\'écriture', function () {
    drAs($this->commerce)->postJson(drUrl($this->commerce, 'province'), drArmy())->assertCreated();
    $id = ProvinceInventoryReserve::sole()->id;

    drAs($this->comte)->putJson(drUrl($this->comte, 'province', $id), drArmy('Armée', 5, ['active' => true, 'version' => 1]))->assertForbidden();
    drAs($this->commerce)->putJson(drUrl($this->commerce, 'province', $id), drArmy('Armée', 7, ['active' => true, 'version' => 1]))->assertOk();

    drAs($this->comte)->getJson(drUrl($this->comte, 'province'))->assertOk()
        ->assertJsonPath('can_write', false)->assertJsonPath('reserves.0.items.0.quantity', 7)->assertJsonPath('reserves.0.version', 2);
});

// ─── Chacun à son niveau ─────────────────────────────────────────────────────

test('le personnage lit et écrit les siennes, et seulement au niveau personnel', function () {
    drAs($this->plain)->postJson(drUrl($this->plain, 'personal'), drArmy())->assertCreated()->assertJsonPath('can_write', true);
    $this->getJson(drUrl($this->plain, 'personal'))->assertOk()->assertJsonPath('can_write', true)->assertJsonPath('reserves.0.name', 'Armée');

    expect(CharacterInventoryReserve::sole()->character_id)->toBe($this->plain->id)
        ->and(CityInventoryReserve::count())->toBe(0)->and(ProvinceInventoryReserve::count())->toBe(0);
});

test('le maire en fonction lit et écrit celles de sa ville, et ne touche pas à celles de la province', function () {
    drAs($this->mayor)->postJson(drUrl($this->mayor, 'city'), drArmy())->assertCreated()->assertJsonPath('can_write', true);
    $this->getJson(drUrl($this->mayor, 'city'))->assertOk()->assertJsonPath('can_write', true)->assertJsonPath('reserves.0.name', 'Armée');
    $this->getJson(drUrl($this->mayor, 'province'))->assertForbidden();
    $this->postJson(drUrl($this->mayor, 'province'), drArmy())->assertForbidden();

    expect(CityInventoryReserve::sole()->city_id)->toBe($this->map['cityA']->id)->and(ProvinceInventoryReserve::count())->toBe(0);
});

test('le commissaire au commerce en fonction lit et écrit celles de sa province, et ne touche pas à celles de la ville', function () {
    drAs($this->commerce)->postJson(drUrl($this->commerce, 'province'), drArmy())->assertCreated()->assertJsonPath('can_write', true);
    $this->getJson(drUrl($this->commerce, 'province'))->assertOk()->assertJsonPath('can_write', true)->assertJsonPath('reserves.0.name', 'Armée');
    $this->getJson(drUrl($this->commerce, 'city'))->assertForbidden();
    $this->postJson(drUrl($this->commerce, 'city'), drArmy())->assertForbidden();

    expect(ProvinceInventoryReserve::sole()->province_id)->toBe($this->map['provinceA']->id)->and(CityInventoryReserve::count())->toBe(0);
});

test('sans poste : ni lecture ni écriture, ni à la ville ni à la province ; le dirigeant n\'a pas non plus la ville', function () {
    drAs($this->mayor)->postJson(drUrl($this->mayor, 'city'), drArmy())->assertCreated();
    drAs($this->commerce)->postJson(drUrl($this->commerce, 'province'), drArmy())->assertCreated()->assertJsonPath('can_write', true);
    $cityId = CityInventoryReserve::sole()->id;
    $provinceId = ProvinceInventoryReserve::sole()->id;
    $before = [DB::table('city_inventory_reserves')->get()->all(), drProvinceRows()];

    foreach ([$this->plain, $this->comte] as $who) {
        drAs($who)->getJson(drUrl($who, 'city'))->assertForbidden();
        $this->postJson(drUrl($who, 'city'), drArmy('Intruse'))->assertForbidden();
        $this->putJson(drUrl($who, 'city', $cityId), drArmy('Intruse', 1, ['active' => false, 'version' => 1]))->assertForbidden();
    }
    drAs($this->plain)->getJson(drUrl($this->plain, 'province'))->assertForbidden();
    $this->postJson(drUrl($this->plain, 'province'), drArmy('Intruse'))->assertForbidden();
    $this->putJson(drUrl($this->plain, 'province', $provinceId), drArmy('Intruse', 1, ['active' => false, 'version' => 1]))->assertForbidden();

    expect([DB::table('city_inventory_reserves')->get()->all(), drProvinceRows()])->toEqual($before);
});

test('le maire dont le mandat est terminé ne lit ni n\'écrit plus rien dans sa ville', function () {
    drAs($this->mayor)->postJson(drUrl($this->mayor, 'city'), drArmy())->assertCreated();
    $id = CityInventoryReserve::sole()->id;
    atGameTime('2026-08-01 12:00');

    $this->getJson(drUrl($this->mayor, 'city'))->assertForbidden();
    $this->postJson(drUrl($this->mayor, 'city'), drArmy('Tard'))->assertForbidden();
    $this->putJson(drUrl($this->mayor, 'city', $id), drArmy('Tard', 1, ['active' => true, 'version' => 1]))->assertForbidden();
    expect(CityInventoryReserve::sole()->version)->toBe(1)->and(CityInventoryReserve::count())->toBe(1);
});

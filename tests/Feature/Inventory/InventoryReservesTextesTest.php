<?php

use App\Models\CharacterInventoryReserve;
use App\Models\CityInventoryReserve;
use App\Models\CityInventorySnapshot;
use App\Models\ProvinceInventoryReserve;
use App\Models\ProvinceInventorySnapshot;
use App\Services\AccountExport;
use App\Support\PolicyChangelog;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;

/*
| Textes validés des Réserves du Bilan des stocks (16/12/2026), côté serveur : messages des refus (FR et EN, lus dans la RÉPONSE),
| entrée du journal des versions de la politique, phrase de l'export du compte. Les textes sont recopiés ici, au mot près, depuis
| le fichier de comportement : jamais lus dans les fichiers du site.
*/

const TXT_PROVINCE_FR = "Seul le commissaire au commerce en fonction gère les réserves de sa province, et l'Office ne connaît pas ce poste pour ce personnage.";
const TXT_PROVINCE_EN = "Only the acting Trade Minister manages their province's reserves, and the Office knows of no such office for this character.";
const TXT_CITY_FR = "Seul le maire en fonction gère les réserves de sa ville, et l'Office ne connaît pas de mandat de maire en cours pour ce personnage.";
const TXT_CITY_EN = "Only the acting mayor manages their city's reserves, and the Office knows of no current mayoral term for this character.";
const TXT_NOT_FOUND_FR = "Cette réserve n'existe pas à ce niveau d'inventaire.";
const TXT_NOT_FOUND_EN = 'This reserve does not exist at this inventory level.';
const TXT_CONFLICT_FR = 'Cette réserve a été modifiée ailleurs depuis votre dernière lecture : rechargez la page avant de la modifier.';
const TXT_CONFLICT_EN = 'This reserve was changed elsewhere since you last read it: reload the page before changing it.';
const TXT_MALFORMED_FR = "Donnez un nom à la réserve et au moins un article, avec une quantité entière d'au moins 1.";
const TXT_MALFORMED_EN = 'Give the reserve a name and at least one item, with a whole quantity of at least 1.';

function txtTooMany(string $locale, int $max): string
{
    return $locale === 'fr' ? "Trop de réserves à ce niveau (au plus {$max})." : "Too many reserves at this level (at most {$max}).";
}

function txtNeedsConfirmation(string $locale, string $date, string $place): string
{
    return $locale === 'fr'
        ? "Cet inventaire est déjà inscrit pour le {$date} ({$place}), avec d'autres réserves. L'inscription sera remplacée, pas effacée : l'ancienne reste conservée."
        : "This inventory is already saved for {$date} ({$place}), with different reserves. The entry will be replaced, not deleted: the old one is kept.";
}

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

function txtUrl($character, string $level, ?int $id = null): string
{
    return "/api/v1/characters/{$character->id}/inventory-reserves/{$level}".($id ? "/{$id}" : '');
}

function txtAs($character)
{
    Passport::actingAs($character->user);

    return test();
}

/** @return array<string, mixed> */
function txtArmy(int $bread = 200, array $more = []): array
{
    return ['name' => 'Armée', 'items' => [['name' => 'Miches de pain', 'quantity' => $bread]]] + $more;
}

const TXT_INVENTORY = "Encombrement : 100\n596Miches de pain2980\n121Morceaux de viande605";

// ─── Règle 1 : refus de droits ───────────────────────────────────────────────

test('écriture refusée au niveau province : le texte du commissaire au commerce, en français et en anglais, pour qui n\'a pas le poste et pour le dirigeant', function () {
    foreach ([$this->plain, $this->mayor, $this->comte] as $who) {
        txtAs($who)->postJson(txtUrl($who, 'province'), txtArmy())->assertForbidden()
            ->assertJsonPath('messages.fr', TXT_PROVINCE_FR)->assertJsonPath('messages.en', TXT_PROVINCE_EN);
    }
    expect(ProvinceInventoryReserve::count())->toBe(0);

    // Témoin : le commissaire au commerce en fonction écrit.
    txtAs($this->commerce)->postJson(txtUrl($this->commerce, 'province'), txtArmy())->assertCreated();
    expect(ProvinceInventoryReserve::count())->toBe(1);
});

test('écriture d\'une réserve existante refusée au niveau province : même texte', function () {
    txtAs($this->commerce)->postJson(txtUrl($this->commerce, 'province'), txtArmy())->assertCreated();
    $id = ProvinceInventoryReserve::sole()->id;

    txtAs($this->comte)->putJson(txtUrl($this->comte, 'province', $id), txtArmy(1, ['active' => true, 'version' => 1]))->assertForbidden()
        ->assertJsonPath('messages.fr', TXT_PROVINCE_FR)->assertJsonPath('messages.en', TXT_PROVINCE_EN);
    expect(ProvinceInventoryReserve::sole()->version)->toBe(1);
});

test('accès refusé au niveau ville : le texte du maire, en français et en anglais, en lecture comme en écriture', function () {
    foreach ([$this->plain, $this->commerce, $this->comte] as $who) {
        txtAs($who)->getJson(txtUrl($who, 'city'))->assertForbidden()
            ->assertJsonPath('messages.fr', TXT_CITY_FR)->assertJsonPath('messages.en', TXT_CITY_EN);
        $this->postJson(txtUrl($who, 'city'), txtArmy())->assertForbidden()
            ->assertJsonPath('messages.fr', TXT_CITY_FR)->assertJsonPath('messages.en', TXT_CITY_EN);
    }
    expect(CityInventoryReserve::count())->toBe(0);

    // Témoin : le maire en fonction lit et écrit.
    txtAs($this->mayor)->postJson(txtUrl($this->mayor, 'city'), txtArmy())->assertCreated();
    $this->getJson(txtUrl($this->mayor, 'city'))->assertOk();
});

test('un refus de ville ne nomme jamais le commissaire, un refus de province jamais le maire', function () {
    $city = txtAs($this->plain)->postJson(txtUrl($this->plain, 'city'), txtArmy())->assertForbidden()->json('messages');
    $province = $this->postJson(txtUrl($this->plain, 'province'), txtArmy())->assertForbidden()->json('messages');

    expect($city['fr'])->toContain('maire')->not->toContain('commissaire')
        ->and($city['en'])->toContain('mayor')->not->toContain('Trade Minister')
        ->and($province['fr'])->toContain('commissaire au commerce')->not->toContain('maire')
        ->and($province['en'])->toContain('Trade Minister')->not->toContain('mayor');
});

// ─── Règle 1 : autres refus ──────────────────────────────────────────────────

test('réserve introuvable : le texte, en français et en anglais', function () {
    txtAs($this->plain)->putJson(txtUrl($this->plain, 'personal', 9999), txtArmy(1, ['active' => true, 'version' => 1]))->assertNotFound()
        ->assertJsonPath('messages.fr', TXT_NOT_FOUND_FR)->assertJsonPath('messages.en', TXT_NOT_FOUND_EN);
});

test('réserve modifiée ailleurs : le texte, en français et en anglais, et rien n\'est écrasé', function () {
    txtAs($this->plain)->postJson(txtUrl($this->plain, 'personal'), txtArmy())->assertCreated();
    $url = txtUrl($this->plain, 'personal', CharacterInventoryReserve::sole()->id);
    $this->putJson($url, txtArmy(100, ['active' => true, 'version' => 1]))->assertOk();

    $this->putJson($url, txtArmy(999, ['active' => true, 'version' => 1]))->assertStatus(409)
        ->assertJsonPath('messages.fr', TXT_CONFLICT_FR)->assertJsonPath('messages.en', TXT_CONFLICT_EN);
    expect(CharacterInventoryReserve::sole()->payload['items'][0]['quantity'])->toBe(100);
});

test('mal remplie : le texte, en français et en anglais, à la création comme à la modification', function (array $body) {
    txtAs($this->plain)->postJson(txtUrl($this->plain, 'personal'), $body)->assertStatus(422)
        ->assertJsonPath('messages.reserve.fr', TXT_MALFORMED_FR)->assertJsonPath('messages.reserve.en', TXT_MALFORMED_EN);

    $this->postJson(txtUrl($this->plain, 'personal'), txtArmy())->assertCreated();
    $this->putJson(txtUrl($this->plain, 'personal', CharacterInventoryReserve::sole()->id), $body + ['active' => true, 'version' => 1])->assertStatus(422)
        ->assertJsonPath('messages.reserve.fr', TXT_MALFORMED_FR)->assertJsonPath('messages.reserve.en', TXT_MALFORMED_EN);
    expect(CharacterInventoryReserve::sole()->version)->toBe(1);
})->with([
    'sans nom' => [['name' => ' ', 'items' => [['name' => 'Pain', 'quantity' => 1]]]],
    'sans objet' => [['name' => 'Armée', 'items' => []]],
    'quantité nulle' => [['name' => 'Armée', 'items' => [['name' => 'Pain', 'quantity' => 0]]]],
    'quantité à virgule' => [['name' => 'Armée', 'items' => [['name' => 'Pain', 'quantity' => 1.5]]]],
]);

test('trop de réserves : le texte porte la borne, 20 actives puis 200 en tout, en français et en anglais', function () {
    foreach (range(1, 20) as $i) {
        CharacterInventoryReserve::create(['character_id' => $this->plain->id, 'payload' => txtArmy()]);
    }
    txtAs($this->plain)->postJson(txtUrl($this->plain, 'personal'), txtArmy())->assertStatus(422)
        ->assertJsonPath('messages.reserve.fr', txtTooMany('fr', 20))->assertJsonPath('messages.reserve.en', txtTooMany('en', 20))
        ->assertJsonPath('messages.reserve.fr', 'Trop de réserves à ce niveau (au plus 20).')
        ->assertJsonPath('messages.reserve.en', 'Too many reserves at this level (at most 20).');

    CharacterInventoryReserve::query()->update(['active' => false]);
    foreach (range(21, 200) as $i) {
        CharacterInventoryReserve::create(['character_id' => $this->plain->id, 'payload' => txtArmy(), 'active' => false]);
    }
    $this->postJson(txtUrl($this->plain, 'personal'), txtArmy())->assertStatus(422)
        ->assertJsonPath('messages.reserve.fr', 'Trop de réserves à ce niveau (au plus 200).')
        ->assertJsonPath('messages.reserve.en', 'Too many reserves at this level (at most 200).');
    expect(CharacterInventoryReserve::count())->toBe(200);
});

test('réactiver au-delà de 20 actives : même texte avec la borne 20', function () {
    foreach (range(1, 19) as $i) {
        CharacterInventoryReserve::create(['character_id' => $this->plain->id, 'payload' => txtArmy()]);
    }
    $off = CharacterInventoryReserve::create(['character_id' => $this->plain->id, 'payload' => txtArmy(), 'active' => false, 'version' => 1]);
    txtAs($this->plain)->postJson(txtUrl($this->plain, 'personal'), txtArmy())->assertCreated();

    $this->putJson(txtUrl($this->plain, 'personal', $off->id), txtArmy(1, ['active' => true, 'version' => 1]))->assertStatus(422)
        ->assertJsonPath('messages.reserve.fr', 'Trop de réserves à ce niveau (au plus 20).')
        ->assertJsonPath('messages.reserve.en', 'Too many reserves at this level (at most 20).');
});

// ─── Règle 1 : même inventaire, autres réserves ──────────────────────────────

test('province, jour même : le texte de confirmation porte la date et le lieu, en français et en anglais', function () {
    txtAs($this->commerce)->postJson("/api/v1/characters/{$this->commerce->id}/inventory/province", ['raw' => TXT_INVENTORY])->assertCreated();
    // Témoin : mêmes réserves (aucune), pas de demande de confirmation.
    $this->postJson("/api/v1/characters/{$this->commerce->id}/inventory/province", ['raw' => TXT_INVENTORY])->assertOk()->assertJsonPath('unchanged', true);
    $this->postJson(txtUrl($this->commerce, 'province'), txtArmy())->assertCreated();

    $this->postJson("/api/v1/characters/{$this->commerce->id}/inventory/province", ['raw' => TXT_INVENTORY])->assertStatus(409)
        ->assertJsonPath('code', 'registry_reserves_need_confirmation')
        ->assertJsonPath('messages.fr', txtNeedsConfirmation('fr', '10/05/2026', 'Artois'))
        ->assertJsonPath('messages.en', txtNeedsConfirmation('en', '10/05/2026', 'Artois'))
        ->assertJsonPath('messages.fr', "Cet inventaire est déjà inscrit pour le 10/05/2026 (Artois), avec d'autres réserves. L'inscription sera remplacée, pas effacée : l'ancienne reste conservée.")
        ->assertJsonPath('messages.en', 'This inventory is already saved for 10/05/2026 (Artois), with different reserves. The entry will be replaced, not deleted: the old one is kept.');
    expect(ProvinceInventorySnapshot::count())->toBe(1);
});

test('province, date passée : le texte de confirmation porte la date notée et le lieu, en français et en anglais', function () {
    $url = "/api/v1/characters/{$this->commerce->id}/inventory/province";
    txtAs($this->commerce)->postJson($url, ['raw' => TXT_INVENTORY, 'date' => '2026-05-05', 'reserves' => [txtArmy()]])->assertCreated();
    // Témoin : les mêmes réserves ne demandent rien.
    $this->postJson($url, ['raw' => TXT_INVENTORY, 'date' => '2026-05-05', 'reserves' => [txtArmy()]])->assertOk()->assertJsonPath('unchanged', true);

    $this->postJson($url, ['raw' => TXT_INVENTORY, 'date' => '2026-05-05', 'reserves' => []])->assertStatus(409)
        ->assertJsonPath('code', 'registry_reserves_need_confirmation')
        ->assertJsonPath('messages.fr', txtNeedsConfirmation('fr', '05/05/2026', 'Artois'))
        ->assertJsonPath('messages.en', txtNeedsConfirmation('en', '05/05/2026', 'Artois'));
    expect(ProvinceInventorySnapshot::sole()->reserves)->toBe([txtArmy()]);
});

test('ville : le même texte, avec le nom de la ville, jour même et date passée', function () {
    $url = "/api/v1/characters/{$this->mayor->id}/inventory/city/registry";
    txtAs($this->mayor)->postJson($url, ['raw' => TXT_INVENTORY])->assertCreated();
    $this->postJson(txtUrl($this->mayor, 'city'), txtArmy())->assertCreated();

    $this->postJson($url, ['raw' => TXT_INVENTORY])->assertStatus(409)
        ->assertJsonPath('messages.fr', txtNeedsConfirmation('fr', '10/05/2026', 'Arras'))
        ->assertJsonPath('messages.en', txtNeedsConfirmation('en', '10/05/2026', 'Arras'));

    $this->postJson($url, ['raw' => TXT_INVENTORY, 'date' => '2026-05-06', 'reserves' => [txtArmy()]])->assertCreated();
    $this->postJson($url, ['raw' => TXT_INVENTORY, 'date' => '2026-05-06', 'reserves' => []])->assertStatus(409)
        ->assertJsonPath('messages.fr', txtNeedsConfirmation('fr', '06/05/2026', 'Arras'))
        ->assertJsonPath('messages.en', txtNeedsConfirmation('en', '06/05/2026', 'Arras'));
    expect(CityInventorySnapshot::count())->toBe(2);
});

// ─── Règle 1 : les fichiers de langue disent la même chose ───────────────────

test('les fichiers de langue portent les textes validés', function () {
    $texts = [
        'reserve_province_not_authorized' => [TXT_PROVINCE_FR, TXT_PROVINCE_EN, []],
        'reserve_city_not_authorized' => [TXT_CITY_FR, TXT_CITY_EN, []],
        'reserve_not_found' => [TXT_NOT_FOUND_FR, TXT_NOT_FOUND_EN, []],
        'reserve_version_conflict' => [TXT_CONFLICT_FR, TXT_CONFLICT_EN, []],
        'reserve_too_many' => [txtTooMany('fr', 7), txtTooMany('en', 7), ['max' => 7]],
        'reserve_malformed' => [TXT_MALFORMED_FR, TXT_MALFORMED_EN, []],
        'registry_reserves_need_confirmation' => [
            txtNeedsConfirmation('fr', ':date', ':place'), txtNeedsConfirmation('en', ':date', ':place'), [],
        ],
    ];
    foreach ($texts as $key => [$fr, $en, $params]) {
        expect(trans("inventory.api.{$key}", $params, 'fr'))->toBe($fr, "{$key} fr")
            ->and(trans("inventory.api.{$key}", $params, 'en'))->toBe($en, "{$key} en");
    }
});

// ─── Règle 2 : journal des versions de la politique ──────────────────────────

test('l\'entrée du journal des versions de la politique porte le texte validé, et elle est substantielle', function () {
    $entry = (new PolicyChangelog)->find('2026-12-16-reserves-bilan-des-stocks');

    expect($entry)->not->toBeNull()
        ->and($entry['substantial'])->toBeTrue()
        ->and($entry['summary']['fr'])->toBe("Le Bilan des stocks permet désormais, avec un compte, de mettre des quantités de côté dans des « réserves ». L'Office en conserve le nom, les objets et les quantités, chiffrés. Vos réserves personnelles ne sont lisibles que de vous et sont supprimées avec votre personnage ; celles d'une ville sont lisibles du maire, celles d'une province du commissaire au commerce et du dirigeant, et elles restent au poste. Le Registre des stocks garde, avec chaque inscription, les réserves actives ce jour-là, ou celles que vous indiquez pour une date passée.")
        ->and($entry['summary']['en'])->toBe("With an account, the Stock Report now lets you set quantities aside in “reserves”. The Office keeps their name, items and quantities, encrypted. Your personal reserves can be read only by you and are deleted with your character; a city's can be read by its mayor, a province's by its Trade Minister and its leader, and they stay with the office. With each entry, the Stock Registry keeps the reserves active that day, or those you enter for a past date.")
        ->and(PolicyChangelog::problems($entry))->toBe([]);
});

// ─── Règle 4 : export du compte ──────────────────────────────────────────────

test('l\'export du compte dit, dans les deux langues, que réglages, réserves et inventaire du poste ne sont pas inclus', function () {
    $fr = "Les réglages, les réserves et l'inventaire de la ville ou de la province que vous gérez (maire, commissaire au commerce), ainsi que les naissances et les prix de la nourriture du Livre des naissances et les bilans du Registre financier, sont rattachés au poste et transmis à votre successeur : ils n'apparaissent pas ici.";
    $en = 'The settings, reserves and inventory of the city or province you manage (mayor, Trade Minister), and the births and food prices of the Birth Register and the reports of the Financial Register, are linked to the office and handed on to your successor: they do not appear here.';

    $built = app(AccountExport::class)->build($this->mayor->user->fresh());
    expect($built['not_included']['shared_data'])->toBe("{$fr} / {$en}");

    Passport::actingAs($this->mayor->user);
    $export = $this->getJson('/api/v1/auth/account/export')->assertOk()->json();
    expect($export['not_included']['shared_data'])->toBe("{$fr} / {$en}")
        ->and(trans('export.not_included.shared_data', [], 'fr'))->toBe($fr)
        ->and(trans('export.not_included.shared_data', [], 'en'))->toBe($en);
});

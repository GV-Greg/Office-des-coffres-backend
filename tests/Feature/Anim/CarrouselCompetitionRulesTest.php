<?php

use App\Models\AnimActivityType;
use App\Models\AnimCarrouselCompetition;
use App\Models\Kingdom;
use App\Models\Province;
use App\Models\User;
use App\Services\AccountDeletion;
use App\Services\CarrouselCompetitions;
use App\Support\DeletionPath;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;

/*
| Le Carrousel, lot L1 — les règles de la compétition, une par une, côté serveur : compte exigé, ouverte/close/rouverte, lieu,
| interrupteur, vie du compte, clôture à 30 jours et purge à 10 ans. Exemples inventés.
*/

beforeEach(function () {
    $this->map = mandateMap();
    $this->host = mandatePlayer($this->map['cityA'], ['pseudo' => 'Pseudo-Temoin']);
    $this->service = app(CarrouselCompetitions::class);
});

afterEach(fn () => Carbon::setTestNow());

function cr1Place($test): array
{
    return [
        'kingdom_id' => $test->map['provinceA']->kingdom_id,
        'province_id' => $test->map['provinceA']->id,
        'city_id' => $test->map['cityA']->id,
    ];
}

/** Une compétition créée par le service (l'interrupteur doit être allumé). */
function cr1Make($test, string $slug = 'tournoi-test', array $extra = [], $host = null): AnimCarrouselCompetition
{
    activateCarrouselType();

    return $test->service->create($host ?? $test->host, $extra + ['slug' => $slug, 'name' => 'Nom '.$slug] + cr1Place($test));
}

function cr1Url($test, ?int $characterId = null): string
{
    return '/api/v1/characters/'.($characterId ?? $test->host->id).'/carrousel-competitions';
}

// ─── Règle 1 — le Carrousel se tient avec un compte ─────────────────────────────────────────────────

test('règle 1 : sans jeton, créer, lister, modifier, clore, rouvrir et supprimer répondent 401 et rien ne change', function () {
    activateCarrouselType();
    $open = cr1Make($this, 'ouverte-a');
    $closed = cr1Make($this, 'close-a');
    $this->service->close($this->host, $closed);

    $this->postJson(cr1Url($this), ['slug' => 'nouvelle', 'name' => 'Nouvelle'] + cr1Place($this))->assertUnauthorized();
    $this->getJson(cr1Url($this))->assertUnauthorized();
    $this->patchJson("/api/v1/carrousel-competitions/{$open->id}", ['name' => 'Volée'])->assertUnauthorized();
    $this->postJson("/api/v1/carrousel-competitions/{$open->id}/close")->assertUnauthorized();
    $this->postJson("/api/v1/carrousel-competitions/{$closed->id}/reopen")->assertUnauthorized();
    $this->deleteJson("/api/v1/carrousel-competitions/{$open->id}")->assertUnauthorized();

    expect(AnimCarrouselCompetition::count())->toBe(2)
        ->and($open->refresh()->name)->toBe('Nom ouverte-a')->and($open->status)->toBe('open')
        ->and($closed->refresh()->status)->toBe('closed');
});

test('règle 1 : le personnage d\'un autre compte ne crée pas à sa place (404), le sien le peut', function () {
    activateCarrouselType();
    $stranger = mandatePlayer($this->map['cityA2']);

    Passport::actingAs($stranger->user);
    $this->postJson(cr1Url($this), ['slug' => 'usurpee', 'name' => 'Usurpée'] + cr1Place($this))->assertNotFound();
    expect(AnimCarrouselCompetition::count())->toBe(0);

    // Témoin : le même geste, avec son propre personnage.
    $this->postJson(cr1Url($this, $stranger->id), ['slug' => 'legitime', 'name' => 'Légitime'] + cr1Place($this))->assertCreated();
    expect(AnimCarrouselCompetition::where('slug', 'legitime')->value('character_id'))->toBe($stranger->id);
});

test('règle 1 : un autre compte ne modifie, ne clôt, ne rouvre ni ne supprime : 403 competition_not_owner, rien ne change', function () {
    activateCarrouselType();
    $open = cr1Make($this, 'ouverte-b');
    $closed = cr1Make($this, 'close-b');
    $this->service->close($this->host, $closed);
    $closedAt = $closed->refresh()->closed_at->toDateTimeString();

    Passport::actingAs(mandatePlayer($this->map['cityA2'])->user);

    $this->patchJson("/api/v1/carrousel-competitions/{$open->id}", ['name' => 'Volée'])
        ->assertForbidden()->assertJsonPath('codes.competition', 'competition_not_owner');
    $this->postJson("/api/v1/carrousel-competitions/{$open->id}/close")
        ->assertForbidden()->assertJsonPath('codes.competition', 'competition_not_owner');
    $this->postJson("/api/v1/carrousel-competitions/{$closed->id}/reopen")
        ->assertForbidden()->assertJsonPath('codes.competition', 'competition_not_owner');
    $this->deleteJson("/api/v1/carrousel-competitions/{$open->id}")
        ->assertForbidden()->assertJsonPath('codes.competition', 'competition_not_owner');
    $this->deleteJson("/api/v1/carrousel-competitions/{$closed->id}")
        ->assertForbidden()->assertJsonPath('codes.competition', 'competition_not_owner');

    expect(AnimCarrouselCompetition::count())->toBe(2)
        ->and($open->refresh()->name)->toBe('Nom ouverte-b')->and($open->status)->toBe('open')
        ->and($closed->refresh()->status)->toBe('closed')->and($closed->closed_at->toDateTimeString())->toBe($closedAt);

    // Témoin : le Tenant, lui, passe.
    Passport::actingAs($this->host->user);
    $this->patchJson("/api/v1/carrousel-competitions/{$open->id}", ['name' => 'Renommée'])->assertOk();
    expect($open->refresh()->name)->toBe('Renommée');
});

test('règle 1 : un autre compte ne lit pas la liste des compétitions d\'un personnage qui n\'est pas le sien', function () {
    activateCarrouselType();
    cr1Make($this, 'privee-a-lire');
    Passport::actingAs(mandatePlayer($this->map['cityA2'])->user);

    $this->getJson(cr1Url($this))->assertNotFound();

    Passport::actingAs($this->host->user);
    $this->getJson(cr1Url($this))->assertOk()->assertJsonCount(1, 'competitions');
});

test('règle 1 : la page partagée se lit sans jeton, ouverte comme close, sans identifiant de compte ni e-mail', function () {
    activateCarrouselType();
    $competition = cr1Make($this, 'page-publique', ['setting' => 'Un décor.']);

    foreach (['open', 'closed'] as $status) {
        if ($status === 'closed') {
            $this->service->close($this->host, $competition);
        }
        $response = $this->getJson('/api/v1/anim/carrousel-competitions/page-publique')->assertOk()
            ->assertJsonPath('competition.status', $status)->assertJsonPath('competition.type', 'carrousel');
        $body = $response->json('competition');

        expect(array_keys($body))->toEqualCanonicalizing(['id', 'slug', 'name', 'type', 'status', 'organizer', 'place', 'setting', 'created_at', 'closed_at'])
            ->and(json_encode($response->json()))->not->toContain($this->host->user->email)->not->toContain('user_id')->not->toContain('character_id');
    }
});

// ─── Règle 2 — ouverte, close, rouverte ─────────────────────────────────────────────────────────────

test('règle 2 : une compétition naît ouverte et un même personnage peut en avoir plusieurs ouvertes', function () {
    activateCarrouselType();
    Passport::actingAs($this->host->user);

    foreach (['une', 'deux', 'trois'] as $slug) {
        $this->postJson(cr1Url($this), ['slug' => "ronde-{$slug}", 'name' => "Ronde {$slug}"] + cr1Place($this))
            ->assertCreated()->assertJsonPath('competition.status', 'open')->assertJsonPath('competition.closed_at', null);
    }

    expect(AnimCarrouselCompetition::where('character_id', $this->host->id)->where('status', 'open')->count())->toBe(3);
    $this->getJson(cr1Url($this))->assertOk()->assertJsonCount(3, 'competitions');
});

test('règle 2 : modifier une compétition close est refusé (422 competition_closed) et rien n\'est changé', function () {
    activateCarrouselType();
    $competition = cr1Make($this, 'a-figer', ['setting' => 'Décor d\'avant.']);
    Passport::actingAs($this->host->user);
    $url = "/api/v1/carrousel-competitions/{$competition->id}";

    // Témoin : ouverte, la modification passe.
    $this->patchJson($url, ['name' => 'Nom ouvert'])->assertOk();
    $this->postJson("{$url}/close")->assertOk();

    $this->patchJson($url, ['name' => 'Nom refusé', 'setting' => 'Décor refusé', 'province_id' => $this->map['provinceB']->id])
        ->assertStatus(422)->assertJsonPath('codes.competition', 'competition_closed');

    $competition->refresh();
    expect($competition->name)->toBe('Nom ouvert')->and($competition->setting)->toBe('Décor d\'avant.')
        ->and($competition->province_id)->toBe($this->map['provinceA']->id)->and($competition->city_id)->toBe($this->map['cityA']->id);
});

test('règle 2 : l\'adresse ne se modifie jamais, ouverte, close ou rouverte', function () {
    activateCarrouselType();
    $competition = cr1Make($this, 'adresse-fixe');
    Passport::actingAs($this->host->user);
    $url = "/api/v1/carrousel-competitions/{$competition->id}";

    $this->patchJson($url, ['slug' => 'autre-adresse', 'name' => 'Autre nom'])->assertStatus(422);
    expect($competition->refresh()->slug)->toBe('adresse-fixe')->and($competition->name)->toBe('Nom adresse-fixe');

    $this->postJson("{$url}/close")->assertOk();
    $this->patchJson($url, ['slug' => 'autre-adresse'])->assertStatus(422);
    $this->postJson("{$url}/reopen")->assertOk();
    $this->patchJson($url, ['slug' => 'autre-adresse'])->assertStatus(422);

    expect($competition->refresh()->slug)->toBe('adresse-fixe');
    $this->getJson('/api/v1/anim/carrousel-competitions/adresse-fixe')->assertOk();
    $this->getJson('/api/v1/anim/carrousel-competitions/autre-adresse')->assertNotFound();
});

test('règle 2 : clore une compétition déjà close est refusé (competition_closed) et la date de clôture ne bouge pas', function () {
    activateCarrouselType();
    atGameTime('2026-12-10 10:00');
    $competition = cr1Make($this, 'deja-close');
    Passport::actingAs($this->host->user);
    $url = "/api/v1/carrousel-competitions/{$competition->id}";

    $this->postJson("{$url}/close")->assertOk()->assertJsonPath('competition.status', 'closed');
    $firstClosedAt = $competition->refresh()->closed_at->toDateTimeString();
    expect($firstClosedAt)->toBe(Carbon::now()->toDateTimeString());

    atGameTime('2026-12-15 10:00');
    $this->postJson("{$url}/close")->assertStatus(422)->assertJsonPath('codes.competition', 'competition_closed');

    expect($competition->refresh()->closed_at->toDateTimeString())->toBe($firstClosedAt);
});

test('règle 2 : rouvrir une compétition ouverte est refusé (competition_not_closed) ; rouvrir une close efface closed_at et permet de modifier', function () {
    activateCarrouselType();
    $competition = cr1Make($this, 'a-rouvrir');
    Passport::actingAs($this->host->user);
    $url = "/api/v1/carrousel-competitions/{$competition->id}";

    $this->postJson("{$url}/reopen")->assertStatus(422)->assertJsonPath('codes.competition', 'competition_not_closed');
    expect($competition->refresh()->status)->toBe('open');

    $this->postJson("{$url}/close")->assertOk();
    expect($competition->refresh()->closed_at)->not->toBeNull();
    $this->patchJson($url, ['name' => 'Pendant la clôture'])->assertStatus(422);

    $this->postJson("{$url}/reopen")->assertOk()->assertJsonPath('competition.status', 'open')->assertJsonPath('competition.closed_at', null);
    expect($competition->refresh()->closed_at)->toBeNull()->and($competition->status)->toBe('open');

    $this->patchJson($url, ['name' => 'Après la réouverture'])->assertOk()->assertJsonPath('competition.name', 'Après la réouverture');
});

test('règle 2 : le Tenant supprime sa compétition ouverte ou close, et l\'adresse redevient libre', function (bool $closed) {
    activateCarrouselType();
    $competition = cr1Make($this, 'a-retirer');
    $witness = cr1Make($this, 'a-garder');
    if ($closed) {
        $this->service->close($this->host, $competition);
    }
    Passport::actingAs($this->host->user);

    $this->deleteJson("/api/v1/carrousel-competitions/{$competition->id}")->assertOk();

    expect(AnimCarrouselCompetition::pluck('slug')->all())->toBe(['a-garder'])->and($witness->refresh()->status)->toBe('open');
    $this->getJson('/api/v1/anim/carrousel-competitions/a-retirer')->assertNotFound();
    // L'adresse est libre : on peut la reprendre.
    $this->postJson(cr1Url($this), ['slug' => 'a-retirer', 'name' => 'Reprise'] + cr1Place($this))->assertCreated();
})->with(['ouverte' => [false], 'close' => [true]]);

// ─── Règle 3 — le lieu ──────────────────────────────────────────────────────────────────────────────

test('règle 3 : un lieu à un, deux ou trois niveaux est accepté', function () {
    activateCarrouselType();
    Passport::actingAs($this->host->user);
    $kingdom = $this->map['provinceA']->kingdom_id;

    $this->postJson(cr1Url($this), ['slug' => 'niveau-un', 'name' => 'Niveau un', 'kingdom_id' => $kingdom])->assertCreated()
        ->assertJsonPath('competition.place.kingdom.name', 'Royaume')
        ->assertJsonPath('competition.place.province', null)->assertJsonPath('competition.place.city', null);

    $this->postJson(cr1Url($this), ['slug' => 'niveau-deux', 'name' => 'Niveau deux', 'kingdom_id' => $kingdom, 'province_id' => $this->map['provinceA']->id])->assertCreated()
        ->assertJsonPath('competition.place.kingdom.name', 'Royaume')->assertJsonPath('competition.place.province.name', 'Artois')
        ->assertJsonPath('competition.place.city', null);

    $this->postJson(cr1Url($this), ['slug' => 'niveau-trois', 'name' => 'Niveau trois'] + cr1Place($this))->assertCreated()
        ->assertJsonPath('competition.place.kingdom.name', 'Royaume')->assertJsonPath('competition.place.province.name', 'Artois')
        ->assertJsonPath('competition.place.city.name', 'Arras');
});

test('règle 3 : le niveau le plus fin donné complète ceux du dessus', function () {
    activateCarrouselType();
    Passport::actingAs($this->host->user);

    $this->postJson(cr1Url($this), ['slug' => 'ville-seule', 'name' => 'Ville seule', 'city_id' => $this->map['cityB']->id])->assertCreated()
        ->assertJsonPath('competition.place.city.name', 'Bourges')
        ->assertJsonPath('competition.place.province.name', 'Berry')
        ->assertJsonPath('competition.place.kingdom.name', 'Royaume');

    $this->postJson(cr1Url($this), ['slug' => 'province-seule', 'name' => 'Province seule', 'province_id' => $this->map['provinceB']->id])->assertCreated()
        ->assertJsonPath('competition.place.city', null)
        ->assertJsonPath('competition.place.province.name', 'Berry')
        ->assertJsonPath('competition.place.kingdom.name', 'Royaume');
});

test('règle 3 : un lieu qui ne se tient pas est refusé (competition_place_mismatch), à la création comme à la modification', function () {
    activateCarrouselType();
    $otherKingdom = Kingdom::factory()->create(['kingdom_name' => 'Autre royaume']);
    $foreignProvince = Province::factory()->create(['kingdom_id' => $otherKingdom->id, 'province_name' => 'Lointaine']);
    Passport::actingAs($this->host->user);

    // Une ville qui n'est pas de la province donnée.
    $this->postJson(cr1Url($this), ['slug' => 'ville-hors-province', 'name' => 'Ville hors province', 'province_id' => $this->map['provinceA']->id, 'city_id' => $this->map['cityB']->id])
        ->assertStatus(422)->assertJsonPath('codes.place', 'competition_place_mismatch');
    // Une province qui n'est pas du royaume donné.
    $this->postJson(cr1Url($this), ['slug' => 'province-hors-roy', 'name' => 'Province hors royaume', 'kingdom_id' => $this->map['provinceA']->kingdom_id, 'province_id' => $foreignProvince->id])
        ->assertStatus(422)->assertJsonPath('codes.place', 'competition_place_mismatch');
    expect(AnimCarrouselCompetition::count())->toBe(0);

    // Même refus à la modification, le lieu d'avant reste.
    $competition = cr1Make($this, 'lieu-a-garder');
    $url = "/api/v1/carrousel-competitions/{$competition->id}";
    $this->patchJson($url, ['province_id' => $this->map['provinceA']->id, 'city_id' => $this->map['cityB']->id])
        ->assertStatus(422)->assertJsonPath('codes.place', 'competition_place_mismatch');
    expect($competition->refresh()->city_id)->toBe($this->map['cityA']->id)->and($competition->province_id)->toBe($this->map['provinceA']->id);

    // Témoin : un lieu cohérent passe.
    $this->patchJson($url, ['province_id' => $this->map['provinceB']->id, 'city_id' => $this->map['cityB']->id])->assertOk();
    expect($competition->refresh()->city_id)->toBe($this->map['cityB']->id);
});

test('règle 3 : aucun lieu est refusé (competition_place_required)', function () {
    activateCarrouselType();
    Passport::actingAs($this->host->user);

    $this->postJson(cr1Url($this), ['slug' => 'sans-lieu', 'name' => 'Sans lieu'])
        ->assertStatus(422)->assertJsonPath('codes.place', 'competition_place_required');
    $this->postJson(cr1Url($this), ['slug' => 'lieu-nul', 'name' => 'Lieu nul', 'kingdom_id' => null, 'province_id' => null, 'city_id' => null])
        ->assertStatus(422)->assertJsonPath('codes.place', 'competition_place_required');

    expect(AnimCarrouselCompetition::count())->toBe(0);
});

// ─── Règle 4 — l'interrupteur ───────────────────────────────────────────────────────────────────────

test('règle 4 : le type carrousel naît inactif : la création est refusée (type_inactive) jusqu\'à son activation', function () {
    // Aucune activation : on part de l'état laissé par les migrations.
    expect(AnimActivityType::where('key', 'carrousel')->value('is_active'))->toBeFalsy();
    Passport::actingAs($this->host->user);

    $this->postJson(cr1Url($this), ['slug' => 'trop-tot', 'name' => 'Trop tôt'] + cr1Place($this))
        ->assertStatus(422)->assertJsonPath('codes.type', 'type_inactive');
    expect(AnimCarrouselCompetition::count())->toBe(0);

    // Témoin : une fois allumé, la même demande passe.
    activateCarrouselType();
    $this->postJson(cr1Url($this), ['slug' => 'trop-tot', 'name' => 'Trop tôt'] + cr1Place($this))->assertCreated();
});

test('règle 4 : éteint après coup, une compétition déjà créée reste lisible et gérable par son Tenant', function () {
    activateCarrouselType();
    $competition = cr1Make($this, 'deja-en-ligne');
    $second = cr1Make($this, 'a-supprimer-eteint');
    AnimActivityType::where('key', 'carrousel')->update(['is_active' => false]);
    Passport::actingAs($this->host->user);
    $url = "/api/v1/carrousel-competitions/{$competition->id}";

    // Refusé : créer.
    $this->postJson(cr1Url($this), ['slug' => 'nouvelle-eteint', 'name' => 'Nouvelle'] + cr1Place($this))
        ->assertStatus(422)->assertJsonPath('codes.type', 'type_inactive');
    expect(AnimCarrouselCompetition::count())->toBe(2);

    // Permis : lire (page partagée, liste), modifier, clore, rouvrir, supprimer.
    $this->getJson('/api/v1/anim/carrousel-competitions/deja-en-ligne')->assertOk()->assertJsonPath('competition.name', 'Nom deja-en-ligne');
    $this->getJson(cr1Url($this))->assertOk()->assertJsonCount(2, 'competitions');
    $this->patchJson($url, ['name' => 'Renommée éteinte'])->assertOk()->assertJsonPath('competition.name', 'Renommée éteinte');
    $this->postJson("{$url}/close")->assertOk()->assertJsonPath('competition.status', 'closed');
    $this->getJson('/api/v1/anim/carrousel-competitions/deja-en-ligne')->assertOk()->assertJsonPath('competition.status', 'closed');
    $this->postJson("{$url}/reopen")->assertOk()->assertJsonPath('competition.status', 'open');
    $this->deleteJson("/api/v1/carrousel-competitions/{$second->id}")->assertOk();

    expect(AnimCarrouselCompetition::pluck('slug')->all())->toBe(['deja-en-ligne']);
});

// ─── Règle 5 — la vie du compte ─────────────────────────────────────────────────────────────────────

test('règle 5 : à la suppression du compte, les compétitions restent, closes, sans lien ; la page ne dit plus le pseudo', function (string $scope) {
    activateCarrouselType();
    atGameTime('2026-12-10 12:00');
    $open = cr1Make($this, 'restee-ouverte', ['setting' => 'Décor conservé.']);
    $closedBefore = cr1Make($this, 'restee-close');
    $this->service->close($this->host, $closedBefore);
    $closedAt = $closedBefore->refresh()->closed_at->toDateTimeString();
    $neighbour = mandatePlayer($this->map['cityA2'], ['pseudo' => 'Voisin-Temoin']);
    $other = cr1Make($this, 'du-voisin', [], $neighbour);
    atGameTime('2026-12-14 08:00');

    if ($scope === 'compte') {
        app(AccountDeletion::class)->deleteUser($this->host->user, DeletionPath::Api);
        expect(User::find($this->host->user_id))->toBeNull();
    } else {
        app(AccountDeletion::class)->deleteCharacter($this->host);
    }

    expect(AnimCarrouselCompetition::count())->toBe(3);
    $open->refresh();
    expect($open->status)->toBe('closed')->and($open->character_id)->toBeNull()
        ->and($open->closed_at->toDateTimeString())->toBe(Carbon::now()->toDateTimeString());
    // Close avant la suppression : elle garde sa date de clôture.
    expect($closedBefore->refresh()->character_id)->toBeNull()->and($closedBefore->closed_at->toDateTimeString())->toBe($closedAt)
        ->and($closedAt)->not->toBe(Carbon::now()->toDateTimeString());
    // Témoin : celle d'un autre compte n'est pas touchée.
    expect($other->refresh()->status)->toBe('open')->and($other->character_id)->toBe($neighbour->id);

    $page = $this->getJson('/api/v1/anim/carrousel-competitions/restee-ouverte')->assertOk()
        ->assertJsonPath('competition.organizer', null)->assertJsonPath('competition.status', 'closed')
        ->assertJsonPath('competition.setting', 'Décor conservé.');
    expect(json_encode($page->json()))->not->toContain('Pseudo-Temoin');
    $this->getJson('/api/v1/anim/carrousel-competitions/du-voisin')->assertOk()->assertJsonPath('competition.organizer', 'Voisin-Temoin');
})->with(['compte' => ['compte'], 'personnage seul' => ['personnage']]);

// ─── Règle 6 — clôture et purge par les tâches ──────────────────────────────────────────────────────

test('règle 6 : anim:close-inactive clôt après plus de 30 jours sans action, pas à 30 jours pile ni avant', function () {
    activateCarrouselType();
    atGameTime('2026-11-01 09:00');
    $competition = cr1Make($this, 'inactive');

    Carbon::setTestNow(Carbon::now()->addDays(29));
    $this->artisan('anim:close-inactive')->assertSuccessful();
    expect($competition->refresh()->status)->toBe('open');

    Carbon::setTestNow(Carbon::now()->addDay()); // 30 jours exactement : pas encore
    $this->artisan('anim:close-inactive')->assertSuccessful();
    expect($competition->refresh()->status)->toBe('open');

    Carbon::setTestNow(Carbon::now()->addMinute()); // juste après
    $this->artisan('anim:close-inactive')->assertSuccessful();
    expect($competition->refresh()->status)->toBe('closed')->and($competition->closed_at)->not->toBeNull();
});

test('règle 6 : modifier une compétition compte comme une action et repousse la clôture', function () {
    activateCarrouselType();
    atGameTime('2026-11-01 09:00');
    $edited = cr1Make($this, 'retouchee');
    $untouched = cr1Make($this, 'laissee');

    Carbon::setTestNow(Carbon::now()->addDays(25));
    Passport::actingAs($this->host->user);
    $this->patchJson("/api/v1/carrousel-competitions/{$edited->id}", ['name' => 'Retouchée'])->assertOk();

    // 40 jours après la création : 15 jours après la retouche.
    Carbon::setTestNow(Carbon::now()->addDays(15));
    $this->artisan('anim:close-inactive')->assertSuccessful();
    expect($untouched->refresh()->status)->toBe('closed')->and($edited->refresh()->status)->toBe('open');

    // 31 jours après la retouche : elle se clôt à son tour.
    Carbon::setTestNow(Carbon::now()->addDays(16));
    $this->artisan('anim:close-inactive')->assertSuccessful();
    expect($edited->refresh()->status)->toBe('closed');
});

test('règle 6 : anim:close-inactive ne touche pas une compétition déjà close (sa date de clôture reste)', function () {
    activateCarrouselType();
    atGameTime('2026-10-01 09:00');
    $competition = cr1Make($this, 'close-de-longtemps');
    $this->service->close($this->host, $competition);
    $closedAt = $competition->refresh()->closed_at->toDateTimeString();

    atGameTime('2026-12-20 09:00');
    $this->artisan('anim:close-inactive')->assertSuccessful();

    expect($competition->refresh()->closed_at->toDateTimeString())->toBe($closedAt);
});

test('règle 6 : anim:purge-closed supprime une compétition sans personnage close depuis plus de 10 ans, pas avant', function () {
    atGameTime('2026-12-21 12:00');
    $over = cr1Make($this, 'dix-ans-plus-un');
    $under = cr1Make($this, 'dix-ans-moins-un');
    foreach ([[$over, Carbon::now()->subYears(10)->subMinute()], [$under, Carbon::now()->subYears(10)->addMinute()]] as [$competition, $closedAt]) {
        $competition->forceFill(['status' => 'closed', 'closed_at' => $closedAt, 'character_id' => null])->save();
    }

    $this->artisan('anim:purge-closed')->assertSuccessful();

    expect(AnimCarrouselCompetition::pluck('slug')->all())->toBe(['dix-ans-moins-un']);
    $this->getJson('/api/v1/anim/carrousel-competitions/dix-ans-plus-un')->assertNotFound();
    $this->getJson('/api/v1/anim/carrousel-competitions/dix-ans-moins-un')->assertOk();
});

test('règle 6 : anim:purge-closed ne supprime jamais une compétition dont le Tenant a son compte, quelle que soit son ancienneté', function () {
    atGameTime('2026-12-21 12:00');
    $withTenant = cr1Make($this, 'tenant-present');
    $withTenant->forceFill(['status' => 'closed', 'closed_at' => Carbon::now()->subYears(40)])->save();
    // Témoin : la même ancienneté, sans personnage, est bien supprimée.
    $orphan = cr1Make($this, 'tenant-parti');
    $orphan->forceFill(['status' => 'closed', 'closed_at' => Carbon::now()->subYears(40), 'character_id' => null])->save();

    $this->artisan('anim:purge-closed')->assertSuccessful();

    expect(AnimCarrouselCompetition::pluck('slug')->all())->toBe(['tenant-present'])
        ->and($withTenant->refresh()->character_id)->toBe($this->host->id);
});

test('règle 6 : anim:purge-closed ne supprime pas une compétition ouverte, même sans personnage et très ancienne', function () {
    atGameTime('2026-12-21 12:00');
    $competition = cr1Make($this, 'ouverte-orpheline');
    $competition->forceFill(['character_id' => null, 'created_at' => Carbon::now()->subYears(30), 'updated_at' => Carbon::now()->subYears(30)])->save();

    $this->artisan('anim:purge-closed')->assertSuccessful();

    expect(AnimCarrouselCompetition::where('slug', 'ouverte-orpheline')->where('status', 'open')->exists())->toBeTrue();
});

test('règle 6 : de la suppression du compte à la purge, la compétition attend 10 ans après sa clôture', function () {
    activateCarrouselType();
    atGameTime('2026-12-21 12:00');
    $competition = cr1Make($this, 'longue-attente');
    $kept = cr1Make($this, 'tenant-reste', [], mandatePlayer($this->map['cityA2']));
    app(AccountDeletion::class)->deleteUser($this->host->user, DeletionPath::Panel);
    expect($competition->refresh()->status)->toBe('closed')->and($competition->character_id)->toBeNull();

    // Neuf ans et onze mois plus tard : elle est encore là.
    atGameTime('2036-11-21 12:00');
    $this->artisan('anim:purge-closed')->assertSuccessful();
    expect(AnimCarrouselCompetition::where('slug', 'longue-attente')->exists())->toBeTrue();

    // Dix ans et un jour plus tard : elle part ; celle dont le Tenant a son compte reste.
    atGameTime('2036-12-22 12:00');
    $this->artisan('anim:purge-closed')->assertSuccessful();
    expect(AnimCarrouselCompetition::pluck('slug')->all())->toBe(['tenant-reste'])->and($kept->refresh()->status)->toBe('open');
});

test('règle 6 : anim:purge-closed --dry-run annonce ce qu\'il supprimerait sans rien supprimer', function () {
    atGameTime('2026-12-21 12:00');
    foreach (['simulee-un', 'simulee-deux'] as $slug) {
        $competition = cr1Make($this, $slug);
        $competition->forceFill(['status' => 'closed', 'closed_at' => Carbon::now()->subYears(11), 'character_id' => null])->save();
    }

    $this->artisan('anim:purge-closed --dry-run')->expectsOutputToContain('Carrousel — simulation : 2 page(s)')->assertSuccessful();
    expect(AnimCarrouselCompetition::count())->toBe(2);

    // Témoin : sans --dry-run, elles partent.
    $this->artisan('anim:purge-closed')->assertSuccessful();
    expect(AnimCarrouselCompetition::count())->toBe(0);
});

<?php

use App\Models\AnimActivityType;
use App\Models\AnimCarrouselCompetition;
use App\Models\Character;
use App\Models\User;
use App\Services\AccountDeletion;
use App\Services\AccountExport;
use App\Services\CarrouselCompetitions;
use App\Services\DashboardJournal;
use App\Support\AnimKinds;
use App\Support\AnimSlug;
use App\Support\DeletionPath;
use Database\Seeders\AnimActivityTypeSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;

/*
| Le Carrousel, lot L1 — la compétition : créer, lire, modifier, clore, rouvrir, supprimer, avec un compte et un personnage ; page
| partagée sans compte ; interrupteur à deux niveaux ; clôture après 30 jours ; suppression du compte (close, lien vidé) ; purge
| 10 ans après la clôture quand plus aucun personnage n'y est rattaché ; surveillance, journal et export.
*/

beforeEach(function () {
    $this->map = mandateMap();
    activateCarrouselType();
    $this->host = mandatePlayer($this->map['cityA'], ['pseudo' => 'Tenant']);
    $this->service = app(CarrouselCompetitions::class);
});

afterEach(fn () => Carbon::setTestNow());

/** Les trois niveaux du lieu de la ville A. */
function carrouselPlace($test): array
{
    return [
        'kingdom_id' => $test->map['provinceA']->kingdom_id,
        'province_id' => $test->map['provinceA']->id,
        'city_id' => $test->map['cityA']->id,
    ];
}

function carrouselCompetition($test, string $slug = 'joutes', array $extra = [], ?Character $host = null): AnimCarrouselCompetition
{
    return $test->service->create($host ?? $test->host, $extra + ['slug' => $slug, 'name' => ucfirst($slug)] + carrouselPlace($test));
}

// ─── Créer ──────────────────────────────────────────────────────────────────────────────────────────

test('le Tenant crée une compétition : nom, adresse, lieu aux trois niveaux, décor ; elle naît ouverte', function () {
    Passport::actingAs($this->host->user);

    $response = $this->postJson("/api/v1/characters/{$this->host->id}/carrousel-competitions", [
        'slug' => 'joutes-de-mai', 'name' => 'Joutes de mai', 'setting' => "Au pied des remparts.\r\nTrois jours de fête.",
    ] + carrouselPlace($this))->assertCreated();

    $response->assertJsonPath('competition.slug', 'joutes-de-mai')
        ->assertJsonPath('competition.name', 'Joutes de mai')
        ->assertJsonPath('competition.type', 'carrousel')
        ->assertJsonPath('competition.status', 'open')
        ->assertJsonPath('competition.organizer', 'Tenant')
        ->assertJsonPath('competition.place.kingdom.name', 'Royaume')
        ->assertJsonPath('competition.place.province.name', 'Artois')
        ->assertJsonPath('competition.place.city.name', 'Arras')
        ->assertJsonPath('competition.setting', "Au pied des remparts.\nTrois jours de fête.")
        ->assertJsonPath('competition.closed_at', null);

    expect(AnimCarrouselCompetition::firstOrFail()->character_id)->toBe($this->host->id);
});

test('le lieu se complète depuis le niveau le plus fin : une ville seule donne sa province et son royaume', function () {
    $competition = $this->service->create($this->host, ['slug' => 'ville-seule', 'name' => 'Ville seule', 'city_id' => $this->map['cityB']->id]);

    expect($competition->city_id)->toBe($this->map['cityB']->id)
        ->and($competition->province_id)->toBe($this->map['provinceB']->id)
        ->and($competition->kingdom_id)->toBe($this->map['provinceB']->kingdom_id);
});

test('le Tenant peut s\'arrêter au royaume ou à la province : les niveaux du dessous restent vides', function () {
    $kingdom = $this->service->create($this->host, ['slug' => 'au-royaume', 'name' => 'Au royaume', 'kingdom_id' => $this->map['provinceA']->kingdom_id]);
    $province = $this->service->create($this->host, ['slug' => 'en-province', 'name' => 'En province', 'province_id' => $this->map['provinceA']->id]);

    expect([$kingdom->kingdom_id, $kingdom->province_id, $kingdom->city_id])->toBe([$this->map['provinceA']->kingdom_id, null, null])
        ->and([$province->kingdom_id, $province->province_id, $province->city_id])->toBe([$this->map['provinceA']->kingdom_id, $this->map['provinceA']->id, null]);
});

test('un lieu qui ne se tient pas est refusé, comme un lieu absent', function () {
    Passport::actingAs($this->host->user);
    $url = "/api/v1/characters/{$this->host->id}/carrousel-competitions";

    // La ville B n'est pas dans la province A.
    $this->postJson($url, ['slug' => 'incoherent', 'name' => 'Incohérent', 'province_id' => $this->map['provinceA']->id, 'city_id' => $this->map['cityB']->id])
        ->assertStatus(422)->assertJsonPath('codes.place', 'competition_place_mismatch');
    $this->postJson($url, ['slug' => 'sans-lieu', 'name' => 'Sans lieu'])
        ->assertStatus(422)->assertJsonPath('codes.place', 'competition_place_required');

    expect(AnimCarrouselCompetition::count())->toBe(0);
});

test('plusieurs compétitions ouvertes à la fois pour le même personnage : la règle « une seule ouverte » ne s\'applique pas', function () {
    Passport::actingAs($this->host->user);
    $url = "/api/v1/characters/{$this->host->id}/carrousel-competitions";

    $this->postJson($url, ['slug' => 'premiere', 'name' => 'Première'] + carrouselPlace($this))->assertCreated();
    $this->postJson($url, ['slug' => 'seconde', 'name' => 'Seconde'] + carrouselPlace($this))->assertCreated();

    expect(AnimCarrouselCompetition::where('status', 'open')->count())->toBe(2);
});

test('l\'adresse suit les règles communes : forme refusée, adresse déjà prise refusée, messages dans les deux langues', function () {
    carrouselCompetition($this, 'prise');
    Passport::actingAs($this->host->user);
    $url = "/api/v1/characters/{$this->host->id}/carrousel-competitions";

    $taken = $this->postJson($url, ['slug' => 'prise', 'name' => 'Autre'] + carrouselPlace($this))->assertStatus(422);
    $taken->assertJsonPath('codes.slug', 'slug_taken');
    expect($taken->json('messages.slug.fr'))->toBeString()->not->toBe('')
        ->and($taken->json('messages.slug.en'))->toBeString()->not->toBe($taken->json('messages.slug.fr'));

    $this->postJson($url, ['slug' => 'Avec-1-chiffre', 'name' => 'Autre'] + carrouselPlace($this))
        ->assertStatus(422)->assertJsonPath('codes.slug', 'slug_invalid');
});

test('l\'aperçu de l\'adresse demande un compte, propose, et dit si elle est prise dans le Carrousel seulement', function () {
    carrouselCompetition($this, 'joutes');
    $this->getJson('/api/v1/anim/carrousel-slug?name=Joutes')->assertUnauthorized();

    Passport::actingAs($this->host->user);
    $this->getJson('/api/v1/anim/carrousel-slug?name=Joutes')->assertOk()
        ->assertJson(['proposal' => 'joutes', 'slug' => 'joutes', 'valid' => true, 'taken' => true, 'min' => AnimSlug::MIN, 'max' => AnimSlug::MAX]);
    $this->getJson('/api/v1/anim/carrousel-slug?name=Grand%20Pas%20d%27armes')->assertOk()
        ->assertJson(['proposal' => 'grand-pas-d-armes', 'valid' => true, 'taken' => false]);
});

test('créer demande un compte, et un personnage de ce compte', function () {
    $url = "/api/v1/characters/{$this->host->id}/carrousel-competitions";
    $this->postJson($url, ['slug' => 'sans-compte', 'name' => 'Sans compte'] + carrouselPlace($this))->assertUnauthorized();

    Passport::actingAs(mandatePlayer($this->map['cityA2'])->user);
    $this->postJson($url, ['slug' => 'pas-le-mien', 'name' => 'Pas le mien'] + carrouselPlace($this))
        ->assertNotFound()->assertJsonPath('code', 'character_not_found');
    $this->getJson($url)->assertNotFound();

    expect(AnimCarrouselCompetition::count())->toBe(0);
});

test('le décor est facultatif et borné à 2 000 caractères', function () {
    Passport::actingAs($this->host->user);
    $url = "/api/v1/characters/{$this->host->id}/carrousel-competitions";

    $this->postJson($url, ['slug' => 'sans-decor', 'name' => 'Sans décor', 'setting' => '   '] + carrouselPlace($this))
        ->assertCreated()->assertJsonPath('competition.setting', null);
    $this->postJson($url, ['slug' => 'juste', 'name' => 'Juste', 'setting' => str_repeat('a', 2000)] + carrouselPlace($this))->assertCreated();
    $this->postJson($url, ['slug' => 'trop-long', 'name' => 'Trop long', 'setting' => str_repeat('a', 2001)] + carrouselPlace($this))->assertStatus(422);

    expect(AnimCarrouselCompetition::count())->toBe(2);
});

// ─── L'interrupteur ─────────────────────────────────────────────────────────────────────────────────

test('le type « carrousel » naît inactif et n\'est une entrée de menu qu\'une fois activé', function () {
    AnimActivityType::where('key', 'carrousel')->update(['is_active' => false]);
    expect($this->getJson('/api/v1/anim/activity-types')->assertOk()->json('types'))->not->toContain('carrousel');

    activateCarrouselType();
    expect($this->getJson('/api/v1/anim/activity-types')->json('types'))->toContain('carrousel');

    // Le semis lui-même : inactif, sans dépendance.
    expect(AnimActivityTypeSeeder::TYPES['carrousel'])->toBeFalse()
        ->and(AnimActivityType::where('key', 'carrousel')->value('parent_id'))->toBeNull();
});

test('interrupteur éteint : la création est refusée ; une compétition déjà créée reste lisible et gérable', function () {
    $competition = carrouselCompetition($this, 'deja-la');
    AnimActivityType::where('key', 'carrousel')->update(['is_active' => false]);
    Passport::actingAs($this->host->user);

    $this->postJson("/api/v1/characters/{$this->host->id}/carrousel-competitions", ['slug' => 'refusee', 'name' => 'Refusée'] + carrouselPlace($this))
        ->assertStatus(422)->assertJsonPath('codes.type', 'type_inactive');
    expect(AnimCarrouselCompetition::count())->toBe(1);

    $this->getJson('/api/v1/anim/carrousel-competitions/deja-la')->assertOk();
    $this->getJson("/api/v1/characters/{$this->host->id}/carrousel-competitions")->assertOk()->assertJsonCount(1, 'competitions');
    $this->patchJson("/api/v1/carrousel-competitions/{$competition->id}", ['name' => 'Renommée'])->assertOk();
    $this->postJson("/api/v1/carrousel-competitions/{$competition->id}/close")->assertOk();
    $this->postJson("/api/v1/carrousel-competitions/{$competition->id}/reopen")->assertOk()->assertJsonPath('competition.status', 'open');
});

test('une ligne dépendante (type d\'épreuve) n\'est jamais une entrée de menu, même active', function () {
    $carrousel = AnimActivityType::where('key', 'carrousel')->firstOrFail();
    AnimActivityType::create(['key' => 'course', 'is_active' => true, 'parent_id' => $carrousel->id]);

    $types = $this->getJson('/api/v1/anim/activity-types')->assertOk()->json('types');

    expect($types)->toContain('carrousel')->not->toContain('course')
        ->and($carrousel->children()->pluck('key')->all())->toBe(['course'])
        ->and(AnimActivityType::where('key', 'course')->firstOrFail()->parent->key)->toBe('carrousel');
});

test('l\'administration montre une ligne dépendante en retrait sous son entrée, avec le même bouton', function () {
    $carrousel = AnimActivityType::where('key', 'carrousel')->firstOrFail();
    $rewards = AnimActivityType::where('key', 'rewards')->firstOrFail();
    $course = AnimActivityType::create(['key' => 'course', 'is_active' => false, 'parent_id' => $carrousel->id]);
    // Une entrée de menu créée APRÈS la ligne dépendante : elle ne doit pas se glisser entre le Carrousel et son type.
    AnimActivityType::create(['key' => 'plus-tard', 'is_active' => false]);

    $html = $this->actingAs(mandateAdmin())->get('/anim')->assertOk()->assertSee('Carrousel')->assertDontSee('Le Carrousel')->getContent();

    expect(substr_count($html, 'data-testid="type-child"'))->toBe(1)
        ->and(strpos($html, '<code>carrousel</code>'))->toBeLessThan(strpos($html, '<code>course</code>'))
        ->and(strpos($html, '<code>course</code>'))->toBeLessThan(strpos($html, '<code>plus-tard</code>'))
        ->and(strpos($html, '<code>rewards</code>'))->toBeLessThan(strpos($html, '<code>carrousel</code>'))
        ->and($html)->toContain(route('anim.types.toggle', $course));

    $this->patch("/anim/types/{$course->id}/toggle")->assertRedirect(route('anim.index'));
    expect($course->refresh()->is_active)->toBeTrue()->and($rewards->refresh()->is_active)->toBeFalse();
});

// ─── Lire ───────────────────────────────────────────────────────────────────────────────────────────

test('la page partagée se lit sans compte dès la création, ouverte puis close', function () {
    $competition = carrouselCompetition($this, 'ouverte-a-tous', ['setting' => 'Le décor.']);

    $this->getJson('/api/v1/anim/carrousel-competitions/ouverte-a-tous')->assertOk()
        ->assertJsonPath('competition.name', 'Ouverte-a-tous')->assertJsonPath('competition.organizer', 'Tenant')
        ->assertJsonPath('competition.status', 'open')->assertJsonPath('competition.setting', 'Le décor.');

    $this->service->close($this->host, $competition);
    $this->getJson('/api/v1/anim/carrousel-competitions/ouverte-a-tous')->assertOk()->assertJsonPath('competition.status', 'closed');

    $this->getJson('/api/v1/anim/carrousel-competitions/inconnue')->assertNotFound()->assertJsonPath('code', 'competition_not_found');
});

test('la page partagée ne donne ni compte ni adresse e-mail : seulement ce que la compétition montre', function () {
    carrouselCompetition($this, 'publique');

    $competition = $this->getJson('/api/v1/anim/carrousel-competitions/publique')->assertOk()->json('competition');

    expect(array_keys($competition))->toEqualCanonicalizing(['id', 'slug', 'name', 'type', 'status', 'organizer', 'place', 'setting', 'created_at', 'closed_at'])
        ->and(json_encode($competition))->not->toContain($this->host->user->email);
});

test('le Tenant retrouve ses compétitions, les plus récentes d\'abord, et jamais celles d\'un autre personnage', function () {
    carrouselCompetition($this, 'ancienne');
    carrouselCompetition($this, 'recente');
    carrouselCompetition($this, 'ailleurs', [], mandatePlayer($this->map['cityA2']));
    Passport::actingAs($this->host->user);

    $slugs = collect($this->getJson("/api/v1/characters/{$this->host->id}/carrousel-competitions")->assertOk()->json('competitions'))->pluck('slug')->all();

    expect($slugs)->toBe(['recente', 'ancienne']);
});

// ─── Modifier, clore, rouvrir, supprimer ────────────────────────────────────────────────────────────

test('le Tenant modifie le nom, le lieu et le décor d\'une compétition ouverte ; l\'adresse ne change plus', function () {
    $competition = carrouselCompetition($this, 'a-modifier', ['setting' => 'Avant.']);
    Passport::actingAs($this->host->user);
    $url = "/api/v1/carrousel-competitions/{$competition->id}";

    $this->patchJson($url, ['name' => 'Nouveau nom', 'setting' => 'Après.', 'province_id' => $this->map['provinceB']->id])->assertOk()
        ->assertJsonPath('competition.name', 'Nouveau nom')->assertJsonPath('competition.setting', 'Après.')
        ->assertJsonPath('competition.place.province.name', 'Berry')->assertJsonPath('competition.place.city', null)
        ->assertJsonPath('competition.slug', 'a-modifier');

    // Un seul champ : les autres ne bougent pas.
    $this->patchJson($url, ['setting' => null])->assertOk()->assertJsonPath('competition.setting', null)->assertJsonPath('competition.name', 'Nouveau nom')
        ->assertJsonPath('competition.place.province.name', 'Berry');

    $this->patchJson($url, ['slug' => 'autre-adresse'])->assertStatus(422);
    expect($competition->refresh()->slug)->toBe('a-modifier');
});

test('une compétition close ne se modifie pas avant d\'être rouverte', function () {
    $competition = carrouselCompetition($this, 'close');
    Passport::actingAs($this->host->user);
    $url = "/api/v1/carrousel-competitions/{$competition->id}";

    $this->postJson("{$url}/close")->assertOk()->assertJsonPath('competition.status', 'closed');
    expect($competition->refresh()->closed_at)->not->toBeNull();

    $this->patchJson($url, ['name' => 'Refusé'])->assertStatus(422)->assertJsonPath('codes.competition', 'competition_closed');
    $this->postJson("{$url}/close")->assertStatus(422)->assertJsonPath('codes.competition', 'competition_closed');
    expect($competition->refresh()->name)->toBe('Close');

    $this->postJson("{$url}/reopen")->assertOk()->assertJsonPath('competition.status', 'open')->assertJsonPath('competition.closed_at', null);
    $this->postJson("{$url}/reopen")->assertStatus(422)->assertJsonPath('codes.competition', 'competition_not_closed');
    $this->patchJson($url, ['name' => 'Accepté'])->assertOk()->assertJsonPath('competition.name', 'Accepté');
});

test('le Tenant supprime sa compétition, ouverte ou close, et l\'adresse redevient libre', function (bool $closed) {
    $competition = carrouselCompetition($this, 'a-supprimer');
    if ($closed) {
        $this->service->close($this->host, $competition);
    }
    Passport::actingAs($this->host->user);

    $this->deleteJson("/api/v1/carrousel-competitions/{$competition->id}")->assertOk();

    expect(AnimCarrouselCompetition::count())->toBe(0)->and(AnimSlug::taken('a-supprimer', AnimCarrouselCompetition::class))->toBeFalse();
    $this->getJson('/api/v1/anim/carrousel-competitions/a-supprimer')->assertNotFound();
})->with(['ouverte' => [false], 'close' => [true]]);

test('un autre compte ne peut ni modifier, ni clore, ni rouvrir, ni supprimer : 403, et rien ne change', function () {
    $competition = carrouselCompetition($this, 'pas-a-toi');
    $closed = carrouselCompetition($this, 'close-pas-a-toi');
    $this->service->close($this->host, $closed);
    Passport::actingAs(mandatePlayer($this->map['cityA2'])->user);

    $this->patchJson("/api/v1/carrousel-competitions/{$competition->id}", ['name' => 'Volée'])->assertForbidden()->assertJsonPath('codes.competition', 'competition_not_owner');
    $this->postJson("/api/v1/carrousel-competitions/{$competition->id}/close")->assertForbidden();
    $this->postJson("/api/v1/carrousel-competitions/{$closed->id}/reopen")->assertForbidden();
    $this->deleteJson("/api/v1/carrousel-competitions/{$competition->id}")->assertForbidden();
    $this->patchJson('/api/v1/carrousel-competitions/999999', ['name' => 'Inconnue'])->assertNotFound();

    expect($competition->refresh()->name)->toBe('Pas-a-toi')->and($competition->status)->toBe('open')
        ->and($closed->refresh()->status)->toBe('closed')->and(AnimCarrouselCompetition::count())->toBe(2);
});

test('sans jeton, aucun geste du Tenant ne passe', function () {
    $competition = carrouselCompetition($this, 'protegee');

    $this->getJson("/api/v1/characters/{$this->host->id}/carrousel-competitions")->assertUnauthorized();
    $this->patchJson("/api/v1/carrousel-competitions/{$competition->id}", ['name' => 'X'])->assertUnauthorized();
    $this->postJson("/api/v1/carrousel-competitions/{$competition->id}/close")->assertUnauthorized();
    $this->postJson("/api/v1/carrousel-competitions/{$competition->id}/reopen")->assertUnauthorized();
    $this->deleteJson("/api/v1/carrousel-competitions/{$competition->id}")->assertUnauthorized();
});

// ─── 30 jours sans action ───────────────────────────────────────────────────────────────────────────

test('une compétition sans action depuis 31 jours est close ; depuis 29 jours, elle reste ouverte', function () {
    atGameTime('2026-11-10 09:00');
    $old = carrouselCompetition($this, 'vieille');
    atGameTime('2026-11-12 09:00');
    $recent = carrouselCompetition($this, 'recente');
    atGameTime('2026-12-11 09:00');

    $this->artisan('anim:close-inactive')->expectsOutputToContain('Carrousel : 1 fermée(s)')->assertSuccessful();

    expect($old->refresh()->status)->toBe('closed')->and($old->closed_at)->not->toBeNull()
        ->and($recent->refresh()->status)->toBe('open');
});

test('une modification et une réouverture relancent l\'horloge des 30 jours', function () {
    atGameTime('2026-10-01 09:00');
    $edited = carrouselCompetition($this, 'modifiee');
    $reopened = carrouselCompetition($this, 'rouverte');
    $this->service->close($this->host, $reopened);
    atGameTime('2026-12-01 09:00');
    $this->service->update($this->host, $edited, ['name' => 'Modifiée depuis']);
    $this->service->reopen($this->host, $reopened);
    atGameTime('2026-12-11 09:00');

    $this->artisan('anim:close-inactive')->assertSuccessful();

    expect($edited->refresh()->status)->toBe('open')->and($reopened->refresh()->status)->toBe('open')
        ->and($this->service->lastActionAt($edited))->toBeInstanceOf(Carbon::class);
});

test('une compétition bientôt close paraît dans l\'alerte du tableau de bord, avec son nom et son Tenant', function () {
    atGameTime('2026-11-10 09:00');
    carrouselCompetition($this, 'bientot-close');
    atGameTime('2026-12-05 09:00'); // 25 jours sans action : 5 jours avant la fermeture

    $this->actingAs(mandateAdmin())->get('/dashboard')->assertOk()->assertSee('Bientot-close')->assertSee('org. Tenant');
});

// ─── Suppression du compte ou du personnage ─────────────────────────────────────────────────────────

test('à la suppression du compte, les compétitions ouvertes sont closes, puis le lien est vidé ; rien n\'est supprimé', function (string $path) {
    atGameTime('2026-12-10 12:00');
    $open = carrouselCompetition($this, 'ouverte');
    $closedBefore = carrouselCompetition($this, 'deja-close');
    $this->service->close($this->host, $closedBefore);
    $closedAt = $closedBefore->refresh()->closed_at->toDateTimeString();
    $other = carrouselCompetition($this, 'd-un-autre', [], mandatePlayer($this->map['cityA2'], ['pseudo' => 'Voisin']));
    $user = $this->host->user;
    atGameTime('2026-12-12 12:00');

    match ($path) {
        'api' => (function () use ($user) {
            Passport::actingAs($user);
            $this->deleteJson('/api/v1/auth/account', ['password' => 'password'])->assertNoContent();
        })->call($this),
        'admin' => $this->actingAs(mandateAdmin())->delete("/users/{$user->id}")->assertRedirect(),
        'profile' => $this->actingAs($user)->delete('/profile', ['password' => 'password'])->assertRedirect('/'),
    };

    expect(User::find($user->id))->toBeNull()->and(AnimCarrouselCompetition::count())->toBe(3);
    $open->refresh();
    expect($open->status)->toBe('closed')->and($open->closed_at->toDateTimeString())->toBe(Carbon::now()->toDateTimeString())
        ->and($open->character_id)->toBeNull();
    // Une compétition déjà close garde sa date de clôture ; celle d'un autre compte n'est pas touchée.
    expect($closedBefore->refresh()->closed_at->toDateTimeString())->toBe($closedAt)->and($closedBefore->character_id)->toBeNull()
        ->and($other->refresh()->status)->toBe('open')->and($other->character_id)->not->toBeNull();
})->with(['api', 'admin', 'profile']);

test('la page partagée d\'une compétition sans Tenant reste lisible, close, sans nom d\'organisateur', function () {
    $competition = carrouselCompetition($this, 'orpheline', ['setting' => 'Le décor reste.']);

    app(AccountDeletion::class)->deleteUser($this->host->user, DeletionPath::Api);

    $this->getJson('/api/v1/anim/carrousel-competitions/orpheline')->assertOk()
        ->assertJsonPath('competition.status', 'closed')->assertJsonPath('competition.organizer', null)
        ->assertJsonPath('competition.name', 'Orpheline')->assertJsonPath('competition.setting', 'Le décor reste.')
        ->assertJsonPath('competition.place.city.name', 'Arras');
    expect(json_encode($this->getJson('/api/v1/anim/carrousel-competitions/orpheline')->json()))->not->toContain('Tenant');
    expect($competition->refresh()->character_id)->toBeNull();
});

test('la suppression d\'un personnage seul clôt aussi ses compétitions', function () {
    $competition = carrouselCompetition($this, 'du-personnage');

    app(AccountDeletion::class)->deleteCharacter($this->host);

    expect($competition->refresh()->status)->toBe('closed')->and($competition->character_id)->toBeNull();
});

test('contrôle positif : sans la porte unique, la base vide le lien mais laisse la compétition ouverte', function () {
    $competition = carrouselCompetition($this, 'contournee');

    $this->host->delete(); // le défaut que la porte unique empêche

    expect($competition->refresh()->character_id)->toBeNull()->and($competition->status)->toBe('open');
});

test('la table est en catégorie C : le lien vers le personnage se vide, le nom du Tenant n\'est jamais recopié', function () {
    $key = collect(Schema::getForeignKeys('anim_carrousel_competitions'))->firstWhere('columns', ['character_id']);

    expect($key['foreign_table'])->toBe('characters')->and(strtolower($key['on_delete']))->toBe('set null')
        ->and(Schema::getColumnListing('anim_carrousel_competitions'))->toEqualCanonicalizing([
            'id', 'slug', 'name', 'character_id', 'kingdom_id', 'province_id', 'city_id', 'setting', 'status', 'closed_at', 'created_at', 'updated_at',
        ]);
});

// ─── Purge : 10 ans après la clôture, sans personnage rattaché ──────────────────────────────────────

/** Une compétition close il y a $closedAgo ; $orphan : son personnage a été supprimé (lien vidé). */
function closedCompetition($test, string $slug, string $closedAgo, bool $orphan): AnimCarrouselCompetition
{
    $competition = carrouselCompetition($test, $slug);
    $test->service->closeNow($competition);
    $competition->forceFill(['closed_at' => Carbon::now()->sub($closedAgo), 'character_id' => $orphan ? null : $competition->character_id])->save();

    return $competition->refresh();
}

test('une compétition sans personnage, close depuis plus de 10 ans, est supprimée et son adresse libérée', function () {
    closedCompetition($this, 'tres-vieille', '10 years 1 day', true);

    $this->artisan('anim:purge-closed')->expectsOutputToContain('Carrousel : 1 page(s)')->assertSuccessful();

    expect(AnimCarrouselCompetition::count())->toBe(0)->and(AnimSlug::taken('tres-vieille', AnimCarrouselCompetition::class))->toBeFalse();
});

test('une compétition sans personnage, close depuis moins de 10 ans, est gardée', function () {
    closedCompetition($this, 'neuf-ans', '9 years 11 months', true);

    $this->artisan('anim:purge-closed')->assertSuccessful();

    expect(AnimCarrouselCompetition::where('slug', 'neuf-ans')->exists())->toBeTrue();
});

test('tant que le Tenant a son compte, sa compétition n\'est JAMAIS purgée, même close depuis très longtemps', function () {
    closedCompetition($this, 'avec-tenant', '30 years', false);

    $this->artisan('anim:purge-closed')->assertSuccessful();

    expect(AnimCarrouselCompetition::where('slug', 'avec-tenant')->exists())->toBeTrue();
});

test('une compétition sans personnage encore ouverte n\'est pas purgée', function () {
    $competition = carrouselCompetition($this, 'ouverte-orpheline');
    $competition->forceFill(['character_id' => null, 'created_at' => Carbon::now()->subYears(20)])->save();

    $this->artisan('anim:purge-closed')->assertSuccessful();

    expect(AnimCarrouselCompetition::count())->toBe(1);
});

test('--dry-run compte les compétitions à purger sans rien supprimer', function () {
    closedCompetition($this, 'simulee', '11 years', true);

    $this->artisan('anim:purge-closed --dry-run')->expectsOutputToContain('Carrousel — simulation : 1 page(s)')->assertSuccessful();

    expect(AnimCarrouselCompetition::count())->toBe(1);
});

test('le Carrousel n\'a pas de mode sans compte : il est hors des genres où l\'administrateur a un recours', function () {
    expect(collect(AnimKinds::anonymous())->pluck('key')->all())->toBe(['decode', 'rewards'])
        ->and(collect(AnimKinds::all())->pluck('key')->all())->toBe(['decode', 'rewards', 'carrousel'])
        ->and(AnimKinds::find('carrousel')['anonymous'])->toBeFalse()
        ->and(AnimCarrouselCompetition::RETENTION_YEARS)->toBe(10)
        ->and(AnimCarrouselCompetition::INACTIVITY_DAYS)->toBe(30);
});

// ─── Surveillance de l'administration ───────────────────────────────────────────────────────────────

test('la surveillance montre une ligne par compétition : nom, Tenant, date, état ; ni adresse, ni lieu, ni décor, ni geste', function () {
    $competition = carrouselCompetition($this, 'adresse-cachee', ['name' => 'Tournoi des Marches', 'setting' => 'DECOR-TEMOIN']);

    $html = $this->actingAs(mandateAdmin())->get('/anim')->assertOk()
        ->assertSee('Tournoi des Marches')->assertSee('Tenant')->assertSee('Ouverte')->assertSee('Avec compte')
        ->assertDontSee('adresse-cachee')->assertDontSee('DECOR-TEMOIN')->assertDontSee('Arras')->assertDontSee('Artois')
        ->getContent();

    expect(substr_count($html, 'data-testid="competition-row"'))->toBe(1)
        ->and($html)->not->toContain("/anim/activities/carrousel/{$competition->id}");
});

test('la surveillance ne lit de la compétition que les colonnes permises : ni adresse, ni lieu, ni décor', function () {
    carrouselCompetition($this, 'colonnes-vues', ['name' => 'Tournoi surveillé']);
    $sql = [];
    DB::listen(function ($query) use (&$sql) {
        if (str_contains($query->sql, 'anim_carrousel_competitions')) {
            $sql[] = $query->sql;
        }
    });

    $this->actingAs(mandateAdmin())->get('/anim')->assertOk()->assertSee('Tournoi surveillé')->assertSee('Tenant');

    expect($sql)->not->toBeEmpty();
    foreach ($sql as $query) {
        expect($query)->not->toContain('*')->not->toContain('setting')->not->toContain('slug')->not->toContain('city_id');
    }
});

test('la surveillance dit « compte supprimé » pour une compétition sans Tenant, et la date de sa clôture', function () {
    atGameTime('2026-12-10 12:00');
    carrouselCompetition($this, 'orpheline', ['name' => 'Tournoi orphelin']);
    atGameTime('2026-12-11 09:30');
    app(AccountDeletion::class)->deleteUser($this->host->user, DeletionPath::Panel);

    $this->actingAs(mandateAdmin())->get('/anim')->assertOk()
        ->assertSee('Tournoi orphelin')->assertSee('compte supprimé')->assertSee('Clos')
        ->assertSee('10/12/2026 12:00')->assertSee('11/12/2026 09:30');
});

test('aucun geste de l\'administrateur sur une compétition : clore, retirer et lien répondent 404', function () {
    $competition = carrouselCompetition($this, 'intouchable');
    $this->actingAs(mandateAdmin());

    $this->post("/anim/activities/carrousel/{$competition->id}/close")->assertNotFound();
    $this->get("/anim/activities/carrousel/{$competition->id}/delete")->assertNotFound();
    $this->delete("/anim/activities/carrousel/{$competition->id}")->assertNotFound();
    $this->post("/anim/activities/carrousel/{$competition->id}/reset-link")->assertNotFound();

    expect($competition->refresh()->status)->toBe('open')->and(AnimCarrouselCompetition::count())->toBe(1);
});

// ─── Journal d'administration ───────────────────────────────────────────────────────────────────────

test('le journal montre la création et la clôture d\'une compétition, avec son nom et son Tenant, « Avec compte »', function () {
    atGameTime('2026-12-10 12:00');
    $competition = carrouselCompetition($this, 'journalisee', ['name' => 'Tournoi du journal', 'setting' => 'DECOR-TEMOIN']);
    atGameTime('2026-12-11 12:00');
    $this->service->close($this->host, $competition);

    $events = app(DashboardJournal::class)->read('animation')['events'];
    $texts = $events->pluck('text')->all();

    expect($texts)->toContain('Compétition créée : « Tournoi du journal » par Tenant')
        ->toContain('Compétition clôturée : « Tournoi du journal » par Tenant')
        ->and($events->pluck('badge')->unique()->all())->toBe(['with_account'])
        ->and(implode("\n", $texts))->not->toContain('DECOR-TEMOIN')->not->toContain('journalisee')->not->toContain('Arras');
});

test('une réouverture efface la ligne « clôturée » ; une compétition sans Tenant se lit « personnage supprimé »', function () {
    atGameTime('2026-12-10 12:00');
    $reopened = carrouselCompetition($this, 'rouverte', ['name' => 'Tournoi rouvert']);
    $this->service->close($this->host, $reopened);
    $this->service->reopen($this->host, $reopened);

    $texts = app(DashboardJournal::class)->read('animation')['events']->pluck('text')->all();
    expect($texts)->toContain('Compétition créée : « Tournoi rouvert » par Tenant')
        ->not->toContain('Compétition clôturée : « Tournoi rouvert » par Tenant');

    app(AccountDeletion::class)->deleteUser($this->host->user, DeletionPath::Api);

    $texts = app(DashboardJournal::class)->read('animation')['events']->pluck('text')->all();
    expect($texts)->toContain('Compétition créée : « Tournoi rouvert » par personnage supprimé')
        ->toContain('Compétition clôturée : « Tournoi rouvert » par personnage supprimé'); // close par la suppression du compte
});

test('le journal ne lit de la compétition que les colonnes permises', function () {
    carrouselCompetition($this, 'colonnes');
    $sql = [];
    DB::listen(function ($query) use (&$sql) {
        if (str_contains($query->sql, 'anim_carrousel_competitions')) {
            $sql[] = $query->sql;
        }
    });

    app(DashboardJournal::class)->read('animation');

    expect($sql)->toHaveCount(2)->and(DashboardJournal::COLUMNS['anim_carrousel_competitions'])->toBe(['id', 'name', 'character_id', 'created_at', 'closed_at']);
    foreach ($sql as $query) {
        expect($query)->not->toContain('*')->not->toContain('setting')->not->toContain('slug')->not->toContain('city_id');
    }
});

// ─── Export du compte ───────────────────────────────────────────────────────────────────────────────

test('l\'export du compte porte les compétitions de ses personnages : nom, lieu en noms, décor, dates, état', function () {
    atGameTime('2026-12-10 12:00');
    $competition = carrouselCompetition($this, 'exportee', ['name' => 'Tournoi exporté', 'setting' => 'Le décor.']);
    $this->service->close($this->host, $competition);
    carrouselCompetition($this, 'pas-la-mienne', [], mandatePlayer($this->map['cityA2']));

    $export = app(AccountExport::class)->build($this->host->user->fresh())['carrousel_competitions'];

    expect($export)->toHaveCount(1)
        ->and($export[0])->toBe([
            'character' => 'Tenant', 'name' => 'Tournoi exporté', 'slug' => 'exportee',
            'place' => ['city' => 'Arras', 'province' => 'Artois', 'kingdom' => 'Royaume'],
            'setting' => 'Le décor.', 'status' => 'closed',
            'created_at' => '2026-12-10T11:00:00Z', 'closed_at' => '2026-12-10T11:00:00Z',
        ]);
});

test('un compte sans compétition a une section vide dans son export', function () {
    expect(app(AccountExport::class)->build($this->host->user->fresh())['carrousel_competitions'])->toBe([]);
});

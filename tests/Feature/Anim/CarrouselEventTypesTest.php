<?php

use App\Models\AnimActivityType;
use App\Models\User;
use Database\Seeders\AnimActivityTypeSeeder;
use Laravel\Passport\Passport;

/*
| Le Carrousel, lot C1 — les types d'épreuve : semis, lecture par `GET anim/carrousel-event-types`, activation à /anim.
*/

const EVENT_TYPE_KEYS = ['course', 'duel', 'prouesse', 'melee'];

function eventType(string $key): AnimActivityType
{
    return AnimActivityType::where('key', $key)->sole();
}

function setEventTypes(array $keys, bool $active = true): void
{
    AnimActivityType::whereIn('key', $keys)->update(['is_active' => $active]);
}

function readEventTypes($test): array
{
    Passport::actingAs(User::factory()->create());

    return $test->getJson('/api/v1/anim/carrousel-event-types')->assertOk()->json();
}

// ─── Semis ──────────────────────────────────────────────────────────────────────────────────────────

test('le semis crée les quatre types d\'épreuve, rattachés au Carrousel et inactifs', function () {
    AnimActivityType::whereIn('key', EVENT_TYPE_KEYS)->delete();
    expect(AnimActivityType::whereIn('key', EVENT_TYPE_KEYS)->count())->toBe(0);
    // Le Carrousel actif ne doit pas faire naître ses types actifs.
    activateCarrouselType();

    (new AnimActivityTypeSeeder)->run();

    $carrousel = eventType('carrousel');
    expect($carrousel->parent_id)->toBeNull()
        ->and($carrousel->children()->pluck('key')->all())->toBe(EVENT_TYPE_KEYS);
    foreach (EVENT_TYPE_KEYS as $key) {
        expect(eventType($key)->parent_id)->toBe($carrousel->id)
            ->and(eventType($key)->is_active)->toBeFalse();
    }
});

test('rejouer le semis garde l\'état de chaque type existant et n\'en double aucun', function () {
    setEventTypes(['course', 'prouesse']);
    $before = AnimActivityType::orderBy('id')->get(['id', 'key', 'is_active', 'parent_id'])->toArray();

    (new AnimActivityTypeSeeder)->run();
    (new AnimActivityTypeSeeder)->run();

    expect(AnimActivityType::orderBy('id')->get(['id', 'key', 'is_active', 'parent_id'])->toArray())->toBe($before)
        ->and(eventType('course')->is_active)->toBeTrue()
        ->and(eventType('prouesse')->is_active)->toBeTrue()
        ->and(eventType('duel')->is_active)->toBeFalse()
        ->and(eventType('melee')->is_active)->toBeFalse();
});

// ─── Lecture ────────────────────────────────────────────────────────────────────────────────────────

test('sans jeton, la liste des types d\'épreuve répond 401 ; avec un compte elle répond', function () {
    activateCarrouselType();
    setEventTypes(EVENT_TYPE_KEYS);

    $this->getJson('/api/v1/anim/carrousel-event-types')->assertUnauthorized()->assertJsonMissingPath('types');

    // Témoin : un compte sans personnage suffit.
    expect(readEventTypes($this)['types'])->toBe(EVENT_TYPE_KEYS);
});

test('la réponse porte les seules clés des types actifs, dans l\'ordre course, duel, prouesse, mêlée', function () {
    activateCarrouselType();
    // Activés dans le désordre : l'ordre rendu ne dépend ni de l'activation ni de l'alphabet.
    setEventTypes(['melee']);
    setEventTypes(['prouesse']);
    setEventTypes(['course']);

    expect(readEventTypes($this))->toBe(['success' => true, 'types' => ['course', 'prouesse', 'melee']]);

    setEventTypes(['duel']);
    expect(readEventTypes($this))->toBe(['success' => true, 'types' => EVENT_TYPE_KEYS]);
});

test('aucun type actif : la liste est vide, même Carrousel actif', function () {
    activateCarrouselType();

    expect(readEventTypes($this))->toBe(['success' => true, 'types' => []]);

    setEventTypes(['duel']);
    expect(readEventTypes($this)['types'])->toBe(['duel']);
});

test('Carrousel inactif : la liste est vide même si les types sont actifs', function () {
    setEventTypes(EVENT_TYPE_KEYS);
    expect(eventType('carrousel')->is_active)->toBeFalse();

    expect(readEventTypes($this))->toBe(['success' => true, 'types' => []]);

    activateCarrouselType();
    expect(readEventTypes($this)['types'])->toBe(EVENT_TYPE_KEYS);
});

// ─── Administration ─────────────────────────────────────────────────────────────────────────────────

test('à /anim, l\'administrateur active puis désactive chaque type d\'épreuve par le bouton des entrées de menu', function (string $key) {
    activateCarrouselType();
    $admin = mandateAdmin();
    $type = eventType($key);
    $url = route('anim.types.toggle', $type);

    $this->actingAs($admin)->get('/anim')->assertOk()->assertSee('action="'.$url.'"', false);

    $this->actingAs($admin)->patch($url)->assertRedirect(route('anim.index'));
    expect($type->refresh()->is_active)->toBeTrue()
        ->and(AnimActivityType::whereIn('key', EVENT_TYPE_KEYS)->where('is_active', true)->pluck('key')->all())->toBe([$key])
        ->and(readEventTypes($this)['types'])->toBe([$key]);

    $this->actingAs($admin, 'web')->patch($url)->assertRedirect(route('anim.index'));
    expect($type->refresh()->is_active)->toBeFalse()
        ->and(readEventTypes($this)['types'])->toBe([]);
})->with(EVENT_TYPE_KEYS);

test('à /anim, « sans effet » est écrit à côté de chaque type tant que le Carrousel est inactif, et plus ensuite', function () {
    $admin = mandateAdmin();

    $off = $this->actingAs($admin)->get('/anim')->assertOk()->assertSee('Sans effet tant que le Carrousel est inactif.')->getContent();
    expect(substr_count($off, 'data-testid="type-no-effect"'))->toBe(count(EVENT_TYPE_KEYS));

    activateCarrouselType();
    $this->actingAs($admin)->get('/anim')->assertOk()->assertDontSee('data-testid="type-no-effect"', false);
});

test('un compte sans le rôle administrateur ne peut pas activer un type d\'épreuve', function () {
    $type = eventType('duel');

    $this->actingAs(User::factory()->create())->patch(route('anim.types.toggle', $type))->assertForbidden();

    expect($type->refresh()->is_active)->toBeFalse();
});

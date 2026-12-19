<?php

use App\Models\LivestockBirth;
use App\Models\ProvinceLivestockSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;

/*
| Livre des naissances, multiplicateur (serveur). `quantity`, `taken` et `wasted` sont ceux d'UNE opération du jeu ; `times`
| (1 à 10) dit combien de fois elle a été faite le même jour. Le serveur ne multiplie rien. Absent : une fois. Une naissance
| d'avant le multiplicateur est servie à 1 sans être réécrite. Exemples inventés.
*/

beforeEach(function () {
    Notification::fake();
    $this->map = mandateMap();
    $this->province = $this->map['provinceA'];
    atGameTime('2026-05-03 12:00');
    $this->bailli = mandatePlayer($this->map['cityB'], ['pseudo' => 'Intendant']);
    $this->comte = mandatePlayer($this->map['cityB'], ['pseudo' => 'Comte']);
    $this->mandate = approvedCouncil($this->bailli, $this->province, '2026-05-01', '2026-05-03', 'bailli');
    approvedCouncil($this->comte, $this->province, '2026-05-01', '2026-05-03', 'leader');
    atGameTime('2026-05-10 12:00');
    ProvinceLivestockSetting::create(['province_id' => $this->province->id, 'species' => ['cow', 'pig']]);
});

afterEach(fn () => Carbon::setTestNow());

function timesUrl($character, string $suffix = ''): string
{
    Passport::actingAs($character->user);

    return "/api/v1/characters/{$character->id}/livestock".$suffix;
}

function timesRegistryUrl($character): string
{
    Passport::actingAs($character->user);

    return "/api/v1/characters/{$character->id}/finance/registry";
}

function timesBody(array $overrides = []): array
{
    return $overrides + ['born_on' => '2026-05-10', 'species' => 'cow', 'ingredient' => 'maize', 'quantity' => 4, 'taken' => 45, 'wasted' => 0];
}

// ─── Règle 1 : le serveur garde et sert les quatre valeurs telles qu'envoyées ──────────

test('4 vaches au maïs x 3 : les quatre valeurs sont gardées et servies telles qu\'envoyées, rien n\'est multiplié', function () {
    $created = $this->postJson(timesUrl($this->bailli, '/births'), timesBody(['times' => 3]))->assertCreated()
        ->assertJsonPath('birth.quantity', 4)->assertJsonPath('birth.taken', 45)->assertJsonPath('birth.wasted', 0)->assertJsonPath('birth.times', 3);

    expect(LivestockBirth::count())->toBe(1)
        ->and(LivestockBirth::sole()->payload)->toMatchArray(['species' => 'cow', 'ingredient' => 'maize', 'quantity' => 4, 'taken' => 45, 'wasted' => 0, 'times' => 3]);

    $book = $this->getJson(timesUrl($this->comte))->assertOk();
    expect($book->json('births'))->toHaveCount(1)
        ->and($book->json('births.0.id'))->toBe($created->json('birth.id'))
        ->and($book->json('births.0.quantity'))->toBe(4)
        ->and($book->json('births.0.taken'))->toBe(45)
        ->and($book->json('births.0.wasted'))->toBe(0)
        ->and($book->json('births.0.times'))->toBe(3);
});

// ─── Règle 2 : bornes de times ─────────────────────────────────────────────────────────

test('times : 1, 3 et 10 sont acceptés et servis tels quels, y compris sur un lot de 4', function (int $times) {
    $this->postJson(timesUrl($this->bailli, '/births'), timesBody(['times' => $times]))->assertCreated()
        ->assertJsonPath('birth.times', $times)->assertJsonPath('birth.quantity', 4);

    expect(LivestockBirth::sole()->payload['times'])->toBe($times);
    $this->getJson(timesUrl($this->bailli))->assertJsonPath('births.0.times', $times);
})->with([1, 3, 10]);

test('times : 0, 11, -1, 2.5, "abc" et null sont refusés sur le champ times, rien n\'est écrit', function (mixed $times) {
    $url = timesUrl($this->bailli, '/births');

    // Témoin : la même inscription, avec un multiplicateur valide, passe.
    $this->postJson($url, timesBody(['times' => 2]))->assertCreated();
    expect(LivestockBirth::count())->toBe(1);

    $this->postJson($url, timesBody(['times' => $times]))->assertStatus(422)->assertJsonValidationErrors(['times']);

    expect(LivestockBirth::count())->toBe(1);
})->with([0, 11, -1, 2.5, 'abc', null]);

test('times absent : accepté, l\'inscription vaut une fois', function () {
    $this->postJson(timesUrl($this->bailli, '/births'), timesBody())->assertCreated()->assertJsonPath('birth.times', 1);

    expect(LivestockBirth::count())->toBe(1);
    $this->getJson(timesUrl($this->bailli))->assertJsonPath('births.0.times', 1);
});

test('quantity reste de 1 à 4 même avec un multiplicateur', function () {
    $url = timesUrl($this->bailli, '/births');

    $this->postJson($url, timesBody(['quantity' => 5, 'times' => 2]))->assertStatus(422)->assertJsonValidationErrors(['quantity']);
    $this->postJson($url, timesBody(['quantity' => 0, 'times' => 2]))->assertStatus(422)->assertJsonValidationErrors(['quantity']);
    expect(LivestockBirth::count())->toBe(0);

    $this->postJson($url, timesBody(['quantity' => 4, 'times' => 2]))->assertCreated();
    $this->postJson($url, timesBody(['quantity' => 1, 'times' => 2]))->assertCreated();
    expect(LivestockBirth::count())->toBe(2);
});

test('taken et wasted gardent les bornes d\'une opération : 45 x 10 passe, wasted 1 refusé même x 3', function () {
    $url = timesUrl($this->bailli, '/births');

    $this->postJson($url, timesBody(['taken' => 45, 'times' => 10]))->assertCreated()->assertJsonPath('birth.taken', 45)->assertJsonPath('birth.times', 10);
    $this->postJson($url, timesBody(['taken' => 1000, 'times' => 10]))->assertCreated();
    $this->postJson($url, timesBody(['wasted' => 0.99, 'times' => 3]))->assertCreated();
    expect(LivestockBirth::count())->toBe(3);

    $this->postJson($url, timesBody(['wasted' => 1, 'times' => 3]))->assertStatus(422)->assertJsonValidationErrors(['wasted']);
    $this->postJson($url, timesBody(['taken' => 1001, 'times' => 3]))->assertStatus(422)->assertJsonValidationErrors(['taken']);
    $this->postJson($url, timesBody(['taken' => 0, 'times' => 3]))->assertStatus(422)->assertJsonValidationErrors(['taken']);
    expect(LivestockBirth::count())->toBe(3);
});

// ─── Règle 3 : anciennes lignes ────────────────────────────────────────────────────────

test('une naissance d\'avant le multiplicateur est servie à times 1, partout, sans être réécrite', function () {
    $old = LivestockBirth::create([
        'province_id' => $this->province->id,
        'born_on' => '2026-05-08',
        'payload' => ['species' => 'pig', 'ingredient' => 'wheat', 'quantity' => 2, 'taken' => 7, 'wasted' => 0.5],
    ]);
    $rawBefore = DB::table('livestock_births')->where('id', $old->id)->value('payload');

    // Témoin : une ligne neuve x 3 à côté garde son 3.
    $new = $this->postJson(timesUrl($this->bailli, '/births'), timesBody(['times' => 3]))->assertCreated()->json('birth.id');

    $book = $this->getJson(timesUrl($this->bailli))->assertOk();
    $registry = $this->getJson(timesRegistryUrl($this->bailli))->assertOk();

    foreach ([$book, $registry] as $response) {
        $births = collect($response->json('births'))->keyBy('id');
        expect($births)->toHaveCount(2)
            ->and($births[$old->id]['times'])->toBe(1)
            ->and($births[$old->id]['quantity'])->toBe(2)
            ->and($births[$old->id]['taken'])->toBe(7)
            ->and($births[$old->id]['wasted'])->toBe(0.5)
            ->and($births[$old->id]['species'])->toBe('pig')
            ->and($births[$new]['times'])->toBe(3);
    }

    expect(LivestockBirth::find($old->id)->payload)->not->toHaveKey('times')
        ->and(DB::table('livestock_births')->where('id', $old->id)->value('payload'))->toBe($rawBefore);
});

// ─── Règle 4 : retrait ─────────────────────────────────────────────────────────────────

test('retirer une ligne x 3 retire la ligne entière du livre et du Registre ; les autres lignes du jour restent', function () {
    $url = timesUrl($this->bailli, '/births');
    $multiplied = $this->postJson($url, timesBody(['times' => 3]))->assertCreated()->json('birth.id');
    $other = $this->postJson($url, timesBody(['species' => 'pig', 'ingredient' => 'wheat', 'quantity' => 2, 'taken' => 9, 'times' => 2]))->assertCreated()->json('birth.id');

    // Avant le retrait : les deux lignes sont servies (le retrait a donc bien un effet à mesurer).
    expect(collect($this->getJson(timesUrl($this->bailli))->json('births'))->pluck('id')->sort()->values()->all())->toBe(collect([$multiplied, $other])->sort()->values()->all());
    expect($this->getJson(timesRegistryUrl($this->bailli))->json('births'))->toHaveCount(2);

    $this->postJson(timesUrl($this->bailli, "/births/{$multiplied}/withdraw"))->assertOk();

    expect(LivestockBirth::find($multiplied)->withdrawn_at)->not->toBeNull()
        ->and(LivestockBirth::find($other)->withdrawn_at)->toBeNull();

    $book = $this->getJson(timesUrl($this->bailli))->assertOk();
    $registry = $this->getJson(timesRegistryUrl($this->bailli))->assertOk();
    foreach ([$book, $registry] as $response) {
        expect(collect($response->json('births'))->pluck('id')->all())->toBe([$other])
            ->and($response->json('births.0.times'))->toBe(2);
    }
});

// ─── Règle 5 : ce qui ne change pas ────────────────────────────────────────────────────

test('le payload reste chiffré en base, times compris, et aucune réponse ne dit qui a inscrit', function () {
    $created = $this->postJson(timesUrl($this->bailli, '/births'), timesBody(['times' => 7]))->assertCreated();

    $raw = (string) DB::table('livestock_births')->value('payload');
    expect($raw)->not->toBe('')
        ->and($raw)->not->toContain('"times"')
        ->and($raw)->not->toContain('maize')
        ->and(LivestockBirth::sole()->payload['times'])->toBe(7);

    $responses = [
        $created,
        $this->getJson(timesUrl($this->comte))->assertOk(),
        $this->getJson(timesRegistryUrl($this->comte))->assertOk(),
    ];
    foreach ($responses as $response) {
        expect($response->getContent())->not->toContain('Intendant')->not->toContain('character_id');
    }
});

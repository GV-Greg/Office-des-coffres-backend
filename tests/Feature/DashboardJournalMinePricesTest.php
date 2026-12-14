<?php

use App\Models\Character;
use App\Models\Province;
use App\Models\ProvinceMinePrice;
use App\Models\User;
use Illuminate\Support\Carbon;

/*
| Journal du tableau de bord : prix des mines. Un jeu de prix créé donne « Prix mines mis à jour » (daté de created_at) ; un
| jeu corrigé en place (updated_at strictement postérieur à created_at) donne en plus « Prix des mines corrigés »
| (daté de updated_at, signé par updated_by_character_id, sans lien).
|
| L'horloge est figée en UTC : la borne des 30 jours est comparée à des dates stockées en UTC.
*/

afterEach(fn () => Carbon::setTestNow());

const MP_CREATED = 'Prix mines mis à jour : Artois par ';
const MP_CHANGED = 'Prix des mines corrigés : Artois par ';

function mpNow(): Carbon
{
    Carbon::setTestNow(Carbon::parse('2026-12-14 12:00:00', 'UTC'));

    return Carbon::now();
}

/** Le journal tel que la vue le reçoit ($query : « ?domain=… »). */
function mpFeed($test, User $admin, string $query = '')
{
    return $test->actingAs($admin)->get('/dashboard'.$query)->assertOk()->viewData('recentActivity');
}

/** Un jeu de prix de la province Artois, aux dates et auteurs donnés. */
function mpPrice(Province $province, Carbon $created, Carbon $updated, ?Character $createdBy, ?Character $updatedBy): ProvinceMinePrice
{
    return ProvinceMinePrice::factory()->create([
        'province_id' => $province->id,
        'created_by_character_id' => $createdBy?->id,
        'updated_by_character_id' => $updatedBy?->id,
        'created_at' => $created,
        'updated_at' => $updated,
    ]);
}

test('un jeu de prix créé donne la ligne « mis à jour », datée de la création, signée du créateur, même après correction', function () {
    $now = mpNow();
    $admin = mandateAdmin();
    $map = mandateMap();
    $creator = mandatePlayer($map['cityA'], ['pseudo' => 'Createur']);
    $corrector = mandatePlayer($map['cityA2'], ['pseudo' => 'Correcteur']);
    $created = $now->copy()->subDays(10);

    // Témoin : jeu jamais corrigé, sur l'autre province.
    ProvinceMinePrice::factory()->create([
        'province_id' => $map['provinceB']->id, 'created_by_character_id' => $creator->id,
        'created_at' => $now->copy()->subDays(3), 'updated_at' => $now->copy()->subDays(3),
    ]);
    mpPrice($map['provinceA'], $created, $now->copy()->subDays(2), $creator, $corrector);

    $feed = mpFeed($this, $admin);

    $line = $feed->firstWhere('text', MP_CREATED.'Createur');
    expect($line)->not->toBeNull()
        ->and($line['date']->getTimestamp())->toBe($created->getTimestamp())
        ->and($line['domain'])->toBe('economy');

    $untouched = $feed->firstWhere('text', 'Prix mines mis à jour : Berry par Createur');
    expect($untouched)->not->toBeNull()
        ->and($untouched['date']->getTimestamp())->toBe($now->copy()->subDays(3)->getTimestamp());
});

test('un jeu corrigé donne en plus la ligne « corrigés », datée de updated_at, signée du correcteur, en économie et sans lien', function () {
    $now = mpNow();
    $admin = mandateAdmin();
    $map = mandateMap();
    $creator = mandatePlayer($map['cityA'], ['pseudo' => 'Createur']);
    $corrector = mandatePlayer($map['cityA2'], ['pseudo' => 'Correcteur']);
    $updated = $now->copy()->subDays(2);
    mpPrice($map['provinceA'], $now->copy()->subDays(10), $updated, $creator, $corrector);

    $feed = mpFeed($this, $admin);

    $line = $feed->firstWhere('text', MP_CHANGED.'Correcteur');
    expect($line)->not->toBeNull()
        ->and($line['date']->getTimestamp())->toBe($updated->getTimestamp())
        ->and($line['domain'])->toBe('economy')
        ->and($line['url'])->toBeNull();

    // L'auteur de la correction n'est pas le créateur, et la création garde son propre auteur.
    expect($feed->firstWhere('text', MP_CHANGED.'Createur'))->toBeNull()
        ->and($feed->firstWhere('text', MP_CREATED.'Correcteur'))->toBeNull()
        ->and($feed->firstWhere('text', MP_CREATED.'Createur'))->not->toBeNull();
});

test('un jeu créé et jamais corrigé ne produit pas « corrigés », mais une seconde d\'écart suffit', function () {
    $now = mpNow();
    $admin = mandateAdmin();
    $map = mandateMap();
    $creator = mandatePlayer($map['cityA'], ['pseudo' => 'Createur']);
    $at = $now->copy()->subDays(5);

    // Jamais corrigé : updated_at = created_at.
    mpPrice($map['provinceA'], $at, $at->copy(), $creator, $creator);
    // Témoin : une seconde plus tard, sur l'autre province.
    ProvinceMinePrice::factory()->create([
        'province_id' => $map['provinceB']->id, 'created_by_character_id' => $creator->id, 'updated_by_character_id' => $creator->id,
        'created_at' => $at, 'updated_at' => $at->copy()->addSecond(),
    ]);

    $feed = mpFeed($this, $admin);

    expect($feed->firstWhere('text', MP_CREATED.'Createur'))->not->toBeNull()
        ->and($feed->firstWhere('text', MP_CHANGED.'Createur'))->toBeNull()
        ->and($feed->firstWhere('text', 'Prix des mines corrigés : Berry par Createur'))->not->toBeNull();
});

test('la ligne « corrigés » suit la fenêtre de 30 jours sur updated_at, pas sur created_at', function () {
    $now = mpNow();
    $admin = mandateAdmin();
    $map = mandateMap();
    $creator = mandatePlayer($map['cityA'], ['pseudo' => 'Createur']);
    $corrector = mandatePlayer($map['cityA2'], ['pseudo' => 'Correcteur']);

    // Créé il y a 40 jours, corrigé il y a 2 jours : seule la correction est dans la fenêtre.
    mpPrice($map['provinceA'], $now->copy()->subDays(40), $now->copy()->subDays(2), $creator, $corrector);

    $feed = mpFeed($this, $admin);
    expect($feed->firstWhere('text', MP_CHANGED.'Correcteur'))->not->toBeNull()
        ->and($feed->firstWhere('text', MP_CREATED.'Createur'))->toBeNull();
});

test('un jeu corrigé il y a 31 jours ne montre ni « corrigés » ni « mis à jour », 29 jours oui', function () {
    $now = mpNow();
    $admin = mandateAdmin();
    $map = mandateMap();
    $creator = mandatePlayer($map['cityA'], ['pseudo' => 'Createur']);
    $corrector = mandatePlayer($map['cityA2'], ['pseudo' => 'Correcteur']);

    // Hors fenêtre (Artois) et, en témoin, juste dans la fenêtre (Berry).
    mpPrice($map['provinceA'], $now->copy()->subDays(40), $now->copy()->subDays(31), $creator, $corrector);
    ProvinceMinePrice::factory()->create([
        'province_id' => $map['provinceB']->id, 'created_by_character_id' => $creator->id, 'updated_by_character_id' => $corrector->id,
        'created_at' => $now->copy()->subDays(40), 'updated_at' => $now->copy()->subDays(29),
    ]);

    $feed = mpFeed($this, $admin);

    expect($feed->firstWhere('text', 'Prix des mines corrigés : Berry par Correcteur'))->not->toBeNull()
        ->and($feed->filter(fn ($e) => str_contains($e['text'], 'Artois'))->count())->toBe(0);
});

test('l\'auteur de la correction disparu s\'affiche « personnage supprimé »', function () {
    $now = mpNow();
    $admin = mandateAdmin();
    $map = mandateMap();
    $creator = mandatePlayer($map['cityA'], ['pseudo' => 'Createur']);
    $corrector = mandatePlayer($map['cityA2'], ['pseudo' => 'Correcteur']);

    // Témoin : correction d'Artois avec auteur connu ; Berry avec auteur disparu.
    mpPrice($map['provinceA'], $now->copy()->subDays(10), $now->copy()->subDays(2), $creator, $corrector);
    mpPrice($map['provinceB'], $now->copy()->subDays(10), $now->copy()->subDays(2), $creator, null);

    $feed = mpFeed($this, $admin);

    expect($feed->firstWhere('text', MP_CHANGED.'Correcteur'))->not->toBeNull()
        ->and($feed->firstWhere('text', 'Prix des mines corrigés : Berry par personnage supprimé'))->not->toBeNull()
        ->and($feed->firstWhere('text', 'Prix mines mis à jour : Berry par Createur'))->not->toBeNull();
});

test('le filtre économie montre la ligne « corrigés », le filtre animation la cache', function () {
    $now = mpNow();
    $admin = mandateAdmin();
    $map = mandateMap();
    $creator = mandatePlayer($map['cityA'], ['pseudo' => 'Createur']);
    $corrector = mandatePlayer($map['cityA2'], ['pseudo' => 'Correcteur']);
    mpPrice($map['provinceA'], $now->copy()->subDays(10), $now->copy()->subDays(2), $creator, $corrector);

    $economy = mpFeed($this, $admin, '?domain=economy');
    $animation = mpFeed($this, $admin, '?domain=animation');

    expect($economy->firstWhere('text', MP_CHANGED.'Correcteur'))->not->toBeNull()
        ->and($economy->firstWhere('text', MP_CREATED.'Createur'))->not->toBeNull()
        ->and($animation->firstWhere('text', MP_CHANGED.'Correcteur'))->toBeNull()
        ->and($animation->firstWhere('text', MP_CREATED.'Createur'))->toBeNull();
});

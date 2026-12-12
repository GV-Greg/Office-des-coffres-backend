<?php

use App\Exceptions\MandateRefusal;
use App\Models\AnimActivityType;
use App\Models\AnimRewardsGrid;
use App\Models\AnimRewardsList;
use App\Services\AnimActor;
use App\Services\RewardsGridReader;
use App\Services\RewardsGridWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
| Grille des lots — machine d'état, autorisations, lots, tirage, assignation, clôture, réouverture.
| Règle de base : autorisation PAR PROPRIÉTÉ (AnimActor), jamais par mandat.
| Catégorie A : character_id cascadeOnDelete — la suppression du personnage emporte la grille privée et ses lots.
*/

beforeEach(function () {
    $this->map = mandateMap();
    activateRewardsType();
    $this->type = AnimActivityType::where('key', 'rewards')->firstOrFail();
    $this->orga = mandatePlayer($this->map['cityA']);
    $this->other = mandatePlayer($this->map['cityB']);
    $this->workflow = app(RewardsGridWorkflow::class);
});

function rewardsGrid($test, string $name = 'Grille des Marches', array $extra = []): AnimRewardsGrid
{
    return $test->workflow->create($test->orga, $test->type, [
        'slug' => 'grille-des-marches',
        'name' => $name,
        'width' => 3,
        'height' => 3,
        'province_id' => $test->map['provinceA']->id,
    ] + $extra);
}

/** Remplit la grille avec width*height lots et retourne la grille rafraîchie. */
function fillGrid(RewardsGridWorkflow $workflow, $actor, AnimRewardsGrid $grid): AnimRewardsGrid
{
    $n = $grid->capacity();
    for ($i = 1; $i <= $n; $i++) {
        $workflow->addLot($actor, $grid->refresh(), "Lot $i");
    }

    return $grid->refresh();
}

function wfRefusal(callable $call): MandateRefusal
{
    try {
        $call();
    } catch (MandateRefusal $e) {
        return $e;
    }
    throw new RuntimeException('Un refus était attendu.');
}

// ─── Création ────────────────────────────────────────────────────────────────

test('créer une grille privée : statut new, is_anonymous false, dimensions enregistrées', function () {
    $grid = rewardsGrid($this);

    expect($grid->status)->toBe('new')
        ->and($grid->is_anonymous)->toBeFalse()
        ->and($grid->width)->toBe(3)
        ->and($grid->height)->toBe(3)
        ->and($grid->character_id)->toBe($this->orga->id);
});

test('slug invalide ou déjà pris : refus bilingue', function () {
    $e = wfRefusal(fn () => $this->workflow->create($this->orga, $this->type, ['slug' => 'grille-123', 'name' => 'X', 'width' => 3, 'height' => 3, 'province_id' => $this->map['provinceA']->id]));
    expect($e->codes)->toBe(['slug' => 'slug_invalid']);

    rewardsGrid($this);

    $e2 = wfRefusal(fn () => $this->workflow->create($this->other, $this->type, ['slug' => 'grille-des-marches', 'name' => 'Autre', 'width' => 3, 'height' => 3, 'province_id' => $this->map['provinceA']->id]));
    expect($e2->codes)->toBe(['slug' => 'slug_taken']);
});

test('dimensions hors 3–20 : refusées, bornes comprises', function () {
    $try = fn (int $w, int $h) => wfRefusal(fn () => $this->workflow->create($this->orga, $this->type, ['slug' => 'grille-x', 'name' => 'X', 'width' => $w, 'height' => $h, 'province_id' => $this->map['provinceA']->id]));

    foreach ([[2, 3], [3, 2], [21, 3], [3, 21], [0, 3]] as [$w, $h]) {
        expect($try($w, $h)->codes)->toBe(['dimensions' => 'grid_dimensions_invalid']);
    }

    // Les bornes elles-mêmes passent : 3 × 3 (9 cases) et 20 × 20 (400 cases).
    $small = $this->workflow->create($this->orga, $this->type, ['slug' => 'petite-grille', 'name' => 'Petite', 'width' => 3, 'height' => 3, 'province_id' => $this->map['provinceA']->id]);
    $large = $this->workflow->create($this->other, $this->type, ['slug' => 'grande-grille', 'name' => 'Grande', 'width' => 20, 'height' => 20, 'province_id' => $this->map['provinceA']->id]);
    expect($small->capacity())->toBe(9)->and($large->capacity())->toBe(400);
});

test('deux niveaux de lieu à la fois : refusé', function () {
    $e = wfRefusal(fn () => $this->workflow->create($this->orga, $this->type, [
        'slug' => 'grille-x', 'name' => 'X', 'width' => 3, 'height' => 3,
        'kingdom_id' => $this->map['provinceA']->kingdom_id,
        'province_id' => $this->map['provinceA']->id,
    ]));
    expect($e->codes)->toBe(['place' => 'place_exclusive']);
});

test('type désactivé : refusé', function () {
    $this->type->update(['is_active' => false]);
    $e = wfRefusal(fn () => rewardsGrid($this));
    expect($e->codes)->toBe(['type' => 'type_inactive']);
});

test('une seule grille non close par type et par personnage', function () {
    rewardsGrid($this);
    $e = wfRefusal(fn () => $this->workflow->create($this->orga, $this->type, ['slug' => 'autre-grille', 'name' => 'Autre', 'width' => 3, 'height' => 3, 'province_id' => $this->map['provinceA']->id]));
    expect($e->codes)->toBe(['name' => 'grid_already_open']);
});

// ─── Lots et transitions d'état ──────────────────────────────────────────────

test('ajouter un lot : new → incomplete → filled, statut mis à jour', function () {
    $grid = rewardsGrid($this); // 3×3 = 9

    $this->workflow->addLot($this->orga, $grid, 'Épée');
    expect($grid->refresh()->status)->toBe('incomplete');

    for ($i = 2; $i <= 9; $i++) {
        expect($grid->refresh()->status)->toBe('incomplete');
        $this->workflow->addLot($this->orga, $grid->refresh(), "Lot $i");
    }
    expect($grid->refresh()->status)->toBe('filled')
        ->and($grid->lots()->count())->toBe(9);
});

test('grille remplie : un lot de plus est refusé', function () {
    $grid = rewardsGrid($this);
    fillGrid($this->workflow, $this->orga, $grid);

    $e = wfRefusal(fn () => $this->workflow->addLot($this->orga, $grid->refresh(), 'Surplus'));
    expect($e->codes)->toBe(['name' => 'grid_full']);
});

test('retirer un lot : filled → incomplete → new, statut mis à jour', function () {
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this));
    expect($grid->status)->toBe('filled');

    $lot = $grid->lots()->first();
    $this->workflow->removeLot($this->orga, $grid, $lot);
    expect($grid->refresh()->status)->toBe('incomplete');

    foreach ($grid->lots()->get() as $l) {
        $this->workflow->removeLot($this->orga, $grid->refresh(), $l);
    }
    expect($grid->refresh()->status)->toBe('new');
});

test('ajouter / retirer un lot sur une grille tirée (drawed) : refusé', function () {
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this));
    $this->workflow->draw($this->orga, $grid->refresh());
    $grid->refresh();

    $e1 = wfRefusal(fn () => $this->workflow->addLot($this->orga, $grid, 'Extra'));
    expect($e1->codes)->toBe(['activity' => 'grid_not_editable']);

    $lot = $grid->lots()->first();
    $e2 = wfRefusal(fn () => $this->workflow->removeLot($this->orga, $grid, $lot));
    expect($e2->codes)->toBe(['activity' => 'grid_not_editable']);
});

// ─── Tirage ──────────────────────────────────────────────────────────────────

test('draw : chaque lot reçoit une place unique 1..capacity, statut confirmed', function () {
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this)); // 3×3 = 9
    $drawn = $this->workflow->draw($this->orga, $grid->refresh());

    expect($drawn->status)->toBe('confirmed')
        ->and($drawn->drawn_at)->not->toBeNull()
        ->and($drawn->confirmed_at)->not->toBeNull();

    $places = $drawn->lots()->pluck('place')->sort()->values()->all();
    expect($places)->toBe(range(1, 9));
});

test('draw refusé si la grille n\'est pas remplie', function () {
    $grid = rewardsGrid($this);
    $this->workflow->addLot($this->orga, $grid, 'Un seul');
    $e = wfRefusal(fn () => $this->workflow->draw($this->orga, $grid->refresh()));
    expect($e->codes)->toBe(['activity' => 'grid_not_filled']);
});

// Deux onglets : le second a lu la grille « filled » AVANT que le premier ne tire. Le statut est relu sous le verrou (le gardien, 12/12).
test('un retrait lancé sur une grille lue avant un tirage est refusé : la grille tirée reste tirée', function () {
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this));
    $stale = AnimRewardsGrid::findOrFail($grid->id); // lue « filled »
    $this->workflow->draw($this->orga, $grid->refresh());

    $e = wfRefusal(fn () => $this->workflow->removeLot($this->orga, $stale, $stale->lots()->first()));

    expect($e->codes)->toBe(['activity' => 'grid_not_editable'])
        ->and($grid->refresh()->status)->toBe('confirmed')
        ->and($grid->lots()->count())->toBe(9);
});

test('un second tirage lancé sur une grille lue avant le premier est refusé : les places ne sont pas retirées au sort', function () {
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this));
    $stale = AnimRewardsGrid::findOrFail($grid->id); // lue « filled »
    $this->workflow->draw($this->orga, $grid->refresh());
    $places = $grid->lots()->orderBy('id')->pluck('place')->all();

    $e = wfRefusal(fn () => $this->workflow->draw($this->orga, $stale));

    expect($e->codes)->toBe(['activity' => 'grid_not_filled'])
        ->and($grid->lots()->orderBy('id')->pluck('place')->all())->toBe($places);
});

// ─── Assignation ─────────────────────────────────────────────────────────────

test('assign : une case libre reçoit un joueur, seulement en confirmed', function () {
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this));
    $this->workflow->draw($this->orga, $grid->refresh()); // draw → confirmed directement
    $grid->refresh();

    $lot = $grid->lots()->first();
    $updated = $this->workflow->assign($this->orga, $grid, $lot, 'Brunehaut');
    expect($updated->player)->toBe('Brunehaut');

    // Une case libre qu'on « vide » reste libre : rien à refuser.
    $free = $grid->lots()->skip(1)->first();
    expect($this->workflow->assign($this->orga, $grid, $free, null)->player)->toBeNull();
});

test('assign : une case DÉJÀ attribuée ne se modifie ni ne se vide, et rien n\'est écrit', function () {
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this));
    $this->workflow->draw($this->orga, $grid->refresh());
    $grid->refresh();
    $lot = $grid->lots()->first();
    $this->workflow->assign($this->orga, $grid, $lot, 'Brunehaut');

    foreach (['Chlodowald', null] as $other) {
        $e = wfRefusal(fn () => $this->workflow->assign($this->orga, $grid, $lot->refresh(), $other));
        expect($e->codes)->toBe(['activity' => 'lot_already_assigned'])
            ->and($lot->refresh()->player)->toBe('Brunehaut');
    }

    // Le même nom renvoyé (double envoi) ne modifie rien : pas de refus.
    expect($this->workflow->assign($this->orga, $grid, $lot->refresh(), 'Brunehaut')->player)->toBe('Brunehaut');
});

test('assign refusé si pas en confirmed', function () {
    // La grille est en filled (tirage pas encore effectué) : assign doit être refusé.
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this));
    $lot = $grid->lots()->first();
    $e = wfRefusal(fn () => $this->workflow->assign($this->orga, $grid->refresh(), $lot, 'X'));
    expect($e->codes)->toBe(['activity' => 'grid_not_confirmed']);
});

// ─── markTaken ───────────────────────────────────────────────────────────────

test('markTaken : fonctionne en confirmed ET en closed', function () {
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this));
    $this->workflow->draw($this->orga, $grid->refresh()); // draw → confirmed directement
    $grid->refresh();

    $lot = $grid->lots()->first();
    $taken = $this->workflow->markTaken($this->orga, $grid, $lot, true);
    expect($taken->is_taken)->toBeTrue();

    $this->workflow->close($this->orga, $grid->refresh());
    $lot2 = $grid->lots()->skip(1)->first();
    $taken2 = $this->workflow->markTaken($this->orga, $grid->refresh(), $lot2, true);
    expect($taken2->is_taken)->toBeTrue();
});

// ─── Clôture ─────────────────────────────────────────────────────────────────

test('clôture PRIVÉE : statut closed, lots et données conservées, pas de snapshot', function () {
    $grid = rewardsGrid($this);
    $this->workflow->addLot($this->orga, $grid, 'Lot A');
    $closed = $this->workflow->close($this->orga, $grid->refresh());

    expect($closed->status)->toBe('closed')
        ->and($closed->closing_snapshot)->toBeNull()
        ->and($grid->lots()->count())->toBe(1); // lots conservés
});

test('clôture SANS COMPTE : données personnelles effacées, lots CONSERVÉS, snapshot non nul', function () {
    $grid = $this->workflow->createAnonymous($this->type, [
        'slug' => 'grille-anon', 'name' => 'Grille anonyme', 'width' => 3, 'height' => 3,
        'organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe',
        'province_id' => $this->map['provinceA']->id,
    ], null);
    $this->workflow->addLot(AnimActor::forAnonymous($grid), $grid, 'Lot A');

    $actor = AnimActor::forAnonymous($grid);
    $closed = $this->workflow->close($actor, $grid->refresh());

    expect($closed->status)->toBe('closed')
        ->and($closed->closing_snapshot)->not->toBeNull()
        ->and($closed->lots()->count())->toBe(1); // lots communautaires conservés

    // Données personnelles effacées.
    $raw = DB::table('anim_rewards_grids')->where('id', $grid->id)->first();
    expect($raw->password_hash)->toBeNull()
        ->and($raw->creator_ip_hash)->toBeNull();
});

// ─── Réouverture ─────────────────────────────────────────────────────────────

test('réouverture PRIVÉE : revient en confirmed (lots et places conservés)', function () {
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this));
    $this->workflow->draw($this->orga, $grid->refresh());
    $this->workflow->close($this->orga, $grid->refresh());

    $reopened = $this->workflow->reopen($this->orga, $grid->refresh());
    expect($reopened->status)->toBe('confirmed');

    // Les lots gardent leurs places.
    expect($reopened->lots()->whereNull('place')->count())->toBe(0);
});

/** Une grille complète, tirée puis close : le cas où la réouverture est permise. */
function closedDrawnGrid($test, string $slug = 'grille-des-marches'): AnimRewardsGrid
{
    $grid = otherGrid($test, $slug);
    fillGrid($test->workflow, $test->orga, $grid);
    $test->workflow->draw($test->orga, $grid->refresh());
    $test->workflow->close($test->orga, $grid->refresh());

    return $grid->refresh();
}

function otherGrid($test, string $slug, $actor = null): AnimRewardsGrid
{
    return $test->workflow->create($actor ?? $test->orga, $test->type, ['slug' => $slug, 'name' => 'Autre '.$slug, 'width' => 3, 'height' => 3, 'province_id' => $test->map['provinceA']->id]);
}

test('réouverture refusée : activité non close, sans compte', function () {
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this));
    $this->workflow->draw($this->orga, $grid->refresh());

    // Pas encore close.
    $e1 = wfRefusal(fn () => $this->workflow->reopen($this->orga, $grid->refresh()));
    expect($e1->codes)->toBe(['activity' => 'activity_not_closed']);

    // Grille SANS COMPTE close : jamais rouvrable.
    $anon = $this->workflow->createAnonymous($this->type, [
        'slug' => 'grille-anon', 'name' => 'Anon', 'width' => 3, 'height' => 3,
        'organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe',
        'province_id' => $this->map['provinceA']->id,
    ], null);
    $this->workflow->close(AnimActor::forAnonymous($anon), $anon->refresh());
    $e3 = wfRefusal(fn () => $this->workflow->reopen(AnimActor::forAnonymous($anon), $anon->refresh()));
    expect($e3->codes)->toBe(['activity' => 'reopen_anonymous']);
});

test('réouverture : une grille close SANS tirage ne se rouvre jamais, quel que soit son remplissage', function () {
    foreach ([['grille-vide', 0], ['grille-moitie', 4], ['grille-pleine', 9]] as [$slug, $lots]) {
        $grid = otherGrid($this, $slug);
        for ($i = 1; $i <= $lots; $i++) {
            $this->workflow->addLot($this->orga, $grid->refresh(), "Lot $i");
        }
        $this->workflow->close($this->orga, $grid->refresh());

        $e = wfRefusal(fn () => $this->workflow->reopen($this->orga, $grid->refresh()));

        // Avant : elle revenait à `confirmed` sans tirage (ni `drawn_at`, ni places) — un état qui ne mène nulle part.
        expect($e->codes)->toBe(['activity' => 'reopen_not_drawn'])
            ->and($grid->refresh()->status)->toBe('closed')
            ->and($grid->drawn_at)->toBeNull()
            ->and($grid->closed_at)->not->toBeNull();
    }
});

test('réouverture : close APRÈS le tirage, elle revient à confirmed, tirage et places conservés, et l\'attribution continue', function () {
    $grid = closedDrawnGrid($this);
    $drawnAt = $grid->drawn_at;

    $reopened = $this->workflow->reopen($this->orga, $grid->refresh());

    expect($reopened->status)->toBe('confirmed')
        ->and($reopened->closed_at)->toBeNull()
        ->and($reopened->drawn_at->equalTo($drawnAt))->toBeTrue()
        ->and($reopened->lots()->whereNull('place')->count())->toBe(0);

    $lot = $reopened->lots()->first();
    expect($this->workflow->assign($this->orga, $reopened, $lot, 'Brunehaut')->player)->toBe('Brunehaut');
});

test('réouverture refusée dès que l\'organisateur a créé une grille plus récente, même close ; permise de nouveau si elle disparaît', function () {
    $old = closedDrawnGrid($this, 'grille-ancienne');
    $newer = otherGrid($this, 'grille-recente');
    $code = fn () => wfRefusal(fn () => $this->workflow->reopen($this->orga, $old->refresh()))->codes;

    // Une grille plus récente, ouverte…
    expect($code())->toBe(['activity' => 'reopen_superseded']);

    // … ou close, jamais tirée : la règle ne regarde que sa présence.
    $this->workflow->close($this->orga, $newer->refresh());
    expect($code())->toBe(['activity' => 'reopen_superseded']);

    // La grille d'un AUTRE organisateur, plus récente elle aussi, ne compte pas ; rien n'est mémorisé : une fois la plus
    // récente supprimée, l'ancienne est de nouveau rouvrable (décision de Greg).
    otherGrid($this, 'grille-etrangere', $this->other);
    $this->workflow->delete($this->orga, $newer->refresh());

    expect($this->workflow->reopen($this->orga, $old->refresh())->status)->toBe('confirmed');
});

test('la clôture libère la place « une grille ouverte par personnage »', function () {
    $first = rewardsGrid($this);
    $e = wfRefusal(fn () => otherGrid($this, 'grille-deux'));
    expect($e->codes)->toBe(['name' => 'grid_already_open']);

    $this->workflow->close($this->orga, $first->refresh());

    expect(otherGrid($this, 'grille-deux')->status)->toBe('new');
});

test('une grille close SANS tirage n\'est jamais publique et ne révèle aucun lot ; AVEC compte et tirée, le public ne voit que les lots attribués', function () {
    $reader = app(RewardsGridReader::class);

    // Close sans tirage : des lots, mais rien de public.
    $undrawn = otherGrid($this, 'grille-sans-tirage');
    foreach (['A', 'B', 'C', 'D'] as $name) {
        $this->workflow->addLot($this->orga, $undrawn->refresh(), $name);
    }
    $this->workflow->close($this->orga, $undrawn->refresh());
    $undrawn->refresh();

    expect($undrawn->isPublic())->toBeFalse()
        ->and(collect($reader->read($undrawn)['lots'])->pluck('name')->filter()->all())->toBe([])
        ->and(collect($reader->read($undrawn, forOwner: true)['lots'])->pluck('name')->all())->toBe(['A', 'B', 'C', 'D'])
        ->and($reader->read($undrawn, forOwner: true)['can_reopen'])->toBeFalse();

    // Close après le tirage, AVEC compte : publique et rouvrable, mais ses lots non attribués ne sont PAS envoyés (décision de
    // Greg, 12/12/2026) : la réouverture ne pourrait pas les « recacher ». L'organisateur, lui, voit tout.
    $drawn = closedDrawnGrid($this, 'grille-tiree');
    $names = collect($reader->read($drawn)['lots'])->pluck('name');

    expect($drawn->isPublic())->toBeTrue()
        ->and($names->filter()->count())->toBe(0)
        ->and(collect($reader->read($drawn, forOwner: true)['lots'])->pluck('name')->filter()->count())->toBe(9)
        ->and($reader->read($drawn, forOwner: true)['can_reopen'])->toBeTrue();
});

test('close avec compte et tirée : la réponse publique ne contient AUCUN nom de lot non attribué, seulement ceux qu\'un joueur a choisis', function () {
    $reader = app(RewardsGridReader::class);
    $grid = otherGrid($this, 'grille-un-lot-choisi');
    fillGrid($this->workflow, $this->orga, $grid);
    $this->workflow->draw($this->orga, $grid->refresh());
    $claimed = $grid->lots()->orderBy('id')->first();
    $this->workflow->assign($this->orga, $grid->refresh(), $claimed, 'Brunehaut');
    $this->workflow->close($this->orga, $grid->refresh());

    $public = $reader->read($grid->refresh());
    $others = $grid->lots()->where('id', '!=', $claimed->id)->pluck('name')->all();
    $json = json_encode($public, JSON_UNESCAPED_UNICODE);

    expect(collect($public['lots'])->pluck('name')->filter()->all())->toBe([$claimed->name]);
    foreach ($others as $name) {
        expect($json)->not->toContain('"'.$name.'"');
    }
});

test('close SANS compte et tirée : clôture définitive, la page publique révèle TOUS les lots, attribués ou non', function () {
    $reader = app(RewardsGridReader::class);
    $grid = $this->workflow->createAnonymous($this->type, [
        'slug' => 'grille-anon-tiree', 'name' => 'Grille anonyme tirée', 'width' => 3, 'height' => 3,
        'organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe',
        'province_id' => $this->map['provinceA']->id,
    ], null);
    $actor = AnimActor::forAnonymous($grid);
    fillGrid($this->workflow, $actor, $grid);
    $this->workflow->draw($actor, $grid->refresh());
    $this->workflow->assign($actor, $grid->refresh(), $grid->lots()->orderBy('id')->first(), 'Brunehaut');

    // Avant la clôture : les lots non attribués restent cachés.
    expect(collect($reader->read($grid->refresh())['lots'])->pluck('name')->filter()->count())->toBe(1);

    $this->workflow->close($actor, $grid->refresh());

    $names = collect($reader->read($grid->refresh())['lots'])->pluck('name');
    expect($names->filter()->count())->toBe(9)
        ->and($grid->refresh()->isPublic())->toBeTrue();
});

test('close SANS compte et SANS tirage : aucun nom de lot n\'est envoyé', function () {
    $reader = app(RewardsGridReader::class);
    $grid = $this->workflow->createAnonymous($this->type, [
        'slug' => 'anon-sans-tirage', 'name' => 'Grille anonyme', 'width' => 3, 'height' => 3,
        'organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe',
        'province_id' => $this->map['provinceA']->id,
    ], null);
    $actor = AnimActor::forAnonymous($grid);
    $this->workflow->addLot($actor, $grid, 'Lot A');
    $this->workflow->close($actor, $grid->refresh());

    expect(collect($reader->read($grid->refresh())['lots'])->pluck('name')->filter()->all())->toBe([]);
});

test('à la réouverture, les lots non réclamés sont de nouveau cachés ; ceux qu\'un joueur a choisis restent visibles', function () {
    $reader = app(RewardsGridReader::class);
    $grid = otherGrid($this, 'grille-rouverte');
    fillGrid($this->workflow, $this->orga, $grid);
    $this->workflow->draw($this->orga, $grid->refresh());
    $claimed = $grid->lots()->first();
    $this->workflow->assign($this->orga, $grid->refresh(), $claimed, 'Brunehaut');
    $this->workflow->close($this->orga, $grid->refresh());
    // Close, avec compte : le public ne voit que le lot attribué (les 8 autres ne sont pas envoyés).
    expect(collect($reader->read($grid->refresh())['lots'])->pluck('name')->filter()->count())->toBe(1);

    $this->workflow->reopen($this->orga, $grid->refresh());

    $lots = collect($reader->read($grid->refresh())['lots']);
    expect($lots->firstWhere('id', $claimed->id)['name'])->toBe($claimed->name)
        ->and($lots->where('id', '!=', $claimed->id)->pluck('name')->filter()->all())->toBe([]);
});

// ─── Course sur le nombre de lots (G07) ──────────────────────────────────────

test('un lot qui ferait dépasser la capacité est refusé et annulé, même si un autre ajout est passé entre la vérification et l\'écriture', function () {
    $grid = rewardsGrid($this);
    for ($i = 1; $i <= 8; $i++) {
        $this->workflow->addLot($this->orga, $grid->refresh(), "Lot $i");
    }

    // Un second ajout simultané : une ligne de plus apparaît dès qu'on écrit le dernier lot. Avant, rien ne la voyait :
    // la grille gardait 10 lots pour 9 cases, `filled`, et `draw()` lisait une place qui n'existe pas.
    $intruded = false;
    Event::listen('eloquent.creating: '.AnimRewardsList::class, function () use ($grid, &$intruded) {
        if ($intruded) {
            return;
        }
        $intruded = true;
        DB::table('anim_rewards_lists')->insert(['grid_id' => $grid->id, 'name' => 'Intrus', 'created_at' => now(), 'updated_at' => now()]);
    });

    $e = wfRefusal(fn () => $this->workflow->addLot($this->orga, $grid->refresh(), 'Dernier'));

    Event::forget('eloquent.creating: '.AnimRewardsList::class);
    expect($intruded)->toBeTrue()
        ->and($e->codes)->toBe(['name' => 'grid_full'])
        ->and($grid->lots()->count())->toBeLessThanOrEqual($grid->capacity())
        ->and($grid->refresh()->status)->toBe('incomplete');
});

// ─── Suppression ─────────────────────────────────────────────────────────────

test('suppression PRIVÉE close : grille et lots effacés', function () {
    $grid = rewardsGrid($this);
    $this->workflow->addLot($this->orga, $grid, 'X');
    $e = wfRefusal(fn () => $this->workflow->delete($this->orga, $grid->refresh()));
    expect($e->codes)->toBe(['activity' => 'delete_requires_closed']);

    $this->workflow->close($this->orga, $grid->refresh());
    $this->workflow->delete($this->orga, $grid->refresh());

    expect(AnimRewardsGrid::count())->toBe(0)
        ->and(AnimRewardsList::count())->toBe(0);
});

test('suppression SANS COMPTE : refusée pour l\'auteur', function () {
    $anon = $this->workflow->createAnonymous($this->type, [
        'slug' => 'grille-anon', 'name' => 'Anon', 'width' => 3, 'height' => 3,
        'organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe',
        'province_id' => $this->map['provinceA']->id,
    ], null);
    $this->workflow->close(AnimActor::forAnonymous($anon), $anon->refresh());
    $e = wfRefusal(fn () => $this->workflow->delete(AnimActor::forAnonymous($anon), $anon->refresh()));
    expect($e->codes)->toBe(['activity' => 'delete_anonymous']);

    // L'administrateur peut supprimer.
    $this->workflow->deleteByAdmin($anon);
    expect(AnimRewardsGrid::count())->toBe(0);
});

// ─── Autorisation ────────────────────────────────────────────────────────────

test('403 not_owner : un autre personnage ne peut rien faire', function () {
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this));

    foreach ([
        fn () => $this->workflow->addLot($this->other, $grid, 'Extra'),
        fn () => $this->workflow->removeLot($this->other, $grid, $grid->lots()->first()),
        fn () => $this->workflow->draw($this->other, $grid),
        fn () => $this->workflow->close($this->other, $grid),
    ] as $gesture) {
        $e = wfRefusal($gesture);
        expect($e->status)->toBe(403)->and($e->codes)->toBe(['activity' => 'grid_not_owner']);
    }
});

// ─── Catégorie A ─────────────────────────────────────────────────────────────

test('catégorie A : la suppression du personnage emporte la grille privée et ses lots', function () {
    $grid = fillGrid($this->workflow, $this->orga, rewardsGrid($this));
    expect($grid->character_id)->not->toBeNull()
        ->and($grid->lots()->count())->toBe(9);

    // Une grille SANS COMPTE (character_id nul) n'est pas concernée.
    $anon = $this->workflow->createAnonymous($this->type, [
        'slug' => 'grille-anon', 'name' => 'Anon', 'width' => 3, 'height' => 3,
        'province_id' => $this->map['provinceA']->id, 'organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe',
    ], null);

    $this->orga->delete();

    expect(AnimRewardsGrid::find($grid->id))->toBeNull()
        ->and(AnimRewardsList::where('grid_id', $grid->id)->count())->toBe(0)
        ->and(AnimRewardsGrid::find($anon->id))->not->toBeNull();
});

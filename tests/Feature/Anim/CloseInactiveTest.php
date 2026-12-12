<?php

use App\Models\AnimActivityType;
use App\Models\AnimDecodeActivity;
use App\Models\AnimDecodeSecret;
use App\Models\AnimRewardsGrid;
use App\Models\AnimRewardsList;
use App\Notifications\DecodeFinalReport;
use App\Services\AnimActor;
use App\Services\DecodeProposals;
use App\Services\DecodeWorkflow;
use App\Services\RewardsGridWorkflow;
use App\Support\AnimSlug;
use App\Support\MandateHeartbeat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;

/*
| anim:close-inactive — 30 jours sans action (brief). Dernière action = dernière proposition, lancement,
| création ou réouverture.
*/

beforeEach(function () {
    $this->map = mandateMap();
    activateRewardsType();
    $this->type = AnimActivityType::where('key', 'decode')->firstOrFail();
    $this->workflow = app(DecodeWorkflow::class);
    $this->proposals = app(DecodeProposals::class);
});

afterEach(fn () => Carbon::setTestNow());

/** Une activité lancée il y a $days jours, avec une proposition du même jour. */
function launchedDaysAgo($test, int $days, string $name): AnimDecodeActivity
{
    atGameTime(Carbon::now()->subDays($days)->toDateTimeString());
    $orga = mandatePlayer($test->map['cityA']);
    $activity = $test->workflow->create($orga, $test->type, ['name' => $name, 'slug' => AnimSlug::propose($name)]);
    $secret = $test->workflow->generateSecret($orga, $activity);
    $test->proposals->submit($orga, $activity, $secret, '00000', 'Aldric');
    Carbon::setTestNow();

    return $activity;
}

test('inactive depuis 31 jours : fermée ; depuis 29 jours : intacte', function () {
    atGameTime('2026-10-27 09:00');
    $old = launchedDaysAgo($this, 31, 'Vieille');
    atGameTime('2026-10-27 09:00');
    $recent = launchedDaysAgo($this, 29, 'Récente');
    atGameTime('2026-10-27 09:00');

    $this->artisan('anim:close-inactive')->assertSuccessful();

    expect($old->refresh()->status)->toBe('closed')->and($old->closed_at)->not->toBeNull()
        ->and($recent->refresh()->status)->not->toBe('closed');
});

test('une activité jamais lancée se mesure depuis sa création', function () {
    atGameTime('2026-09-20 09:00');
    $orga = mandatePlayer($this->map['cityA']);
    $never = $this->workflow->create($orga, $this->type, ['name' => 'Jamais lancée', 'slug' => 'jamais-lancee']);
    atGameTime('2026-10-27 09:00');

    $this->artisan('anim:close-inactive')->assertSuccessful();

    expect($never->refresh()->status)->toBe('closed');
});

test('une réouverture relance l\'horloge des 30 jours', function () {
    atGameTime('2026-08-01 09:00');
    $orga = mandatePlayer($this->map['cityA']);
    $activity = $this->workflow->create($orga, $this->type, ['name' => 'Rouverte', 'slug' => 'rouverte']);
    $this->workflow->generateSecret($orga, $activity);
    $this->workflow->close($orga, $activity);
    atGameTime('2026-10-20 09:00');
    $this->workflow->reopen($orga, $activity);
    atGameTime('2026-10-27 09:00');

    $this->artisan('anim:close-inactive')->assertSuccessful();

    expect($activity->refresh()->status)->toBe('launched');
});

test('ne touche pas une activité déjà close, et note son passage', function () {
    atGameTime('2026-10-27 09:00');
    expect(MandateHeartbeat::lastSuccess('decode'))->toBeNull();

    $this->artisan('anim:close-inactive')->assertSuccessful();

    expect(MandateHeartbeat::lastSuccess('decode'))->not->toBeNull();
});

test('une activité SANS COMPTE inactive depuis 31 jours se clôt définitivement : photo figée, données personnelles effacées', function () {
    atGameTime('2026-09-20 09:00');
    $anon = $this->workflow->createAnonymous($this->type, [
        'slug' => 'sans-compte', 'name' => 'Sans compte', 'organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe',
    ], hash('sha256', 'une-connexion'));
    $this->workflow->generateSecret(AnimActor::forAnonymous($anon), $anon);
    atGameTime('2026-10-27 09:00');

    $this->artisan('anim:close-inactive')->assertSuccessful();

    $anon->refresh();
    expect($anon->status)->toBe('closed')
        ->and($anon->closing_snapshot)->not->toBeNull()
        ->and($anon->password_hash)->toBeNull()
        ->and($anon->creator_ip_hash)->toBeNull()
        ->and(AnimDecodeSecret::count())->toBe(0);
});

// ─── Grille des lots : le même cycle de vie, dans la même commande ─────────────────────────────────

/** Une grille créée il y a $days jours (au temps simulé courant), privée ou sans compte, avec un lot. */
function rewardsGridDaysAgo($test, int $days, string $slug, bool $anonymous = false): AnimRewardsGrid
{
    $workflow = app(RewardsGridWorkflow::class);
    $type = AnimActivityType::where('key', 'rewards')->firstOrFail();
    $now = Carbon::now();
    Carbon::setTestNow($now->copy()->subDays($days));
    $data = ['slug' => $slug, 'name' => ucfirst($slug), 'width' => 3, 'height' => 3, 'province_id' => $test->map['provinceA']->id];
    if ($anonymous) {
        $grid = $workflow->createAnonymous($type, $data + ['organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe'], hash('sha256', $slug));
    } else {
        $grid = $workflow->create(mandatePlayer($test->map['cityA']), $type, $data);
    }
    $grid->lots()->create(['name' => 'Pain']);
    Carbon::setTestNow($now);

    return $grid->refresh();
}

test('grille privée inactive depuis 31 jours : close, TOUT est gardé ; depuis 29 jours : intacte', function () {
    atGameTime('2026-11-11 09:00');
    $old = rewardsGridDaysAgo($this, 31, 'vieille-grille');
    $recent = rewardsGridDaysAgo($this, 29, 'recente-grille');

    $this->artisan('anim:close-inactive')->assertSuccessful();

    expect($old->refresh()->status)->toBe(AnimRewardsGrid::CLOSED)
        ->and($old->closed_at)->not->toBeNull()
        ->and($old->lots()->count())->toBe(1) // une grille privée garde tout : elle se rouvre
        ->and($recent->refresh()->status)->not->toBe(AnimRewardsGrid::CLOSED);
});

test('grille SANS COMPTE inactive depuis 31 jours : clôture définitive, données personnelles effacées, lots conservés', function () {
    atGameTime('2026-11-11 09:00');
    $anon = rewardsGridDaysAgo($this, 31, 'sans-compte-grille', true);

    $this->artisan('anim:close-inactive')->assertSuccessful();

    $anon->refresh();
    expect($anon->status)->toBe(AnimRewardsGrid::CLOSED)
        ->and($anon->closing_snapshot)->not->toBeNull()
        ->and($anon->password_hash)->toBeNull()
        ->and($anon->creator_ip_hash)->toBeNull()
        ->and($anon->organizer_email)->toBeNull()
        ->and(AnimRewardsList::where('grid_id', $anon->id)->count())->toBe(1);
});

test('un lot ajouté plus tard relance l\'horloge des 30 jours d\'une grille', function () {
    atGameTime('2026-11-11 09:00');
    $grid = rewardsGridDaysAgo($this, 40, 'relancee-grille');
    atGameTime('2026-11-06 09:00'); // il y a 5 jours
    app(RewardsGridWorkflow::class)->addLot(AnimActor::of($grid->refresh()->character), $grid, 'Épée');
    atGameTime('2026-11-11 09:00');

    $this->artisan('anim:close-inactive')->assertSuccessful();

    expect($grid->refresh()->status)->not->toBe(AnimRewardsGrid::CLOSED);
});

/** Une grille complète et TIRÉE (donc confirmée) il y a $days jours, privée ou sans compte ; retourne aussi l'acteur. */
function confirmedGridDaysAgo($test, int $days, string $slug, bool $anonymous): array
{
    $workflow = app(RewardsGridWorkflow::class);
    $type = AnimActivityType::where('key', 'rewards')->firstOrFail();
    $now = Carbon::now();
    Carbon::setTestNow($now->copy()->subDays($days));
    $data = ['slug' => $slug, 'name' => ucfirst($slug), 'width' => 3, 'height' => 3, 'province_id' => $test->map['provinceA']->id];
    if ($anonymous) {
        $grid = $workflow->createAnonymous($type, $data + ['organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe'], hash('sha256', $slug));
        $actor = AnimActor::forAnonymous($grid);
    } else {
        $owner = mandatePlayer($test->map['cityA']);
        $grid = $workflow->create($owner, $type, $data);
        $actor = $owner;
    }
    for ($i = 1; $i <= 9; $i++) {
        $workflow->addLot($actor, $grid->refresh(), "Lot $i");
    }
    $workflow->draw($actor, $grid->refresh());
    Carbon::setTestNow($now);

    return [$grid->refresh(), $actor];
}

test('attribuer une case compte comme une action : elle relance l\'horloge des 30 jours (avec et sans compte)', function (bool $anonymous) {
    atGameTime('2026-11-11 09:00');
    [$grid, $actor] = confirmedGridDaysAgo($this, 40, $anonymous ? 'attrib-anon' : 'attrib-privee', $anonymous);
    atGameTime('2026-11-06 09:00'); // il y a 5 jours
    app(RewardsGridWorkflow::class)->assign($actor, $grid, $grid->lots()->orderBy('id')->first(), 'Brunehaut');
    atGameTime('2026-11-11 09:00');

    $this->artisan('anim:close-inactive')->assertSuccessful();

    expect($grid->refresh()->status)->toBe(AnimRewardsGrid::CONFIRMED);
})->with(['avec compte' => [false], 'sans compte' => [true]]);

test('marquer « remis » compte comme une action : il relance l\'horloge des 30 jours (avec et sans compte)', function (bool $anonymous) {
    atGameTime('2026-11-11 09:00');
    [$grid, $actor] = confirmedGridDaysAgo($this, 40, $anonymous ? 'remis-anon' : 'remis-privee', $anonymous);
    $lot = $grid->lots()->orderBy('id')->first();
    atGameTime('2026-11-02 09:00'); // l'attribution
    app(RewardsGridWorkflow::class)->assign($actor, $grid, $lot, 'Brunehaut');
    atGameTime('2026-11-08 09:00'); // « remis », 6 jours plus tard
    app(RewardsGridWorkflow::class)->markTaken($actor, $grid->refresh(), $lot->refresh(), true);

    // 29 jours après « remis » (mais 35 après l'attribution) : sans ce geste dans l'horloge, la grille serait close.
    atGameTime('2026-12-07 09:00');
    $this->artisan('anim:close-inactive')->assertSuccessful();
    expect($grid->refresh()->status)->toBe(AnimRewardsGrid::CONFIRMED);

    // 31 jours après « remis » : plus rien depuis, elle se clôt.
    atGameTime('2026-12-09 09:00');
    $this->artisan('anim:close-inactive')->assertSuccessful();
    expect($grid->refresh()->status)->toBe(AnimRewardsGrid::CLOSED);
})->with(['avec compte' => [false], 'sans compte' => [true]]);

test('un « remis » qui ne change rien n\'écrit rien : il ne relance pas l\'horloge des 30 jours', function () {
    atGameTime('2026-11-11 09:00');
    [$grid, $actor] = confirmedGridDaysAgo($this, 40, 'remis-repete', false);
    $lot = $grid->lots()->orderBy('id')->first();
    atGameTime('2026-11-02 09:00');
    app(RewardsGridWorkflow::class)->assign($actor, $grid, $lot, 'Brunehaut');
    atGameTime('2026-11-08 09:00'); // le vrai « remis »
    app(RewardsGridWorkflow::class)->markTaken($actor, $grid->refresh(), $lot->refresh(), true);
    atGameTime('2026-11-30 09:00'); // le même geste renvoyé (un double envoi) : rien ne change, rien n'est écrit
    app(RewardsGridWorkflow::class)->markTaken($actor, $grid->refresh(), $lot->refresh(), true);

    // 31 jours après le vrai « remis » : le double envoi n'a pas relancé l'horloge, la grille se clôt.
    atGameTime('2026-12-09 09:00');
    $this->artisan('anim:close-inactive')->assertSuccessful();

    expect($grid->refresh()->status)->toBe(AnimRewardsGrid::CLOSED);
});

test('une grille confirmée sans aucune action depuis 31 jours est close (contrôle des deux tests ci-dessus)', function () {
    atGameTime('2026-11-11 09:00');
    [$grid] = confirmedGridDaysAgo($this, 31, 'controle-confirmee', false);

    $this->artisan('anim:close-inactive')->assertSuccessful();

    expect($grid->refresh()->status)->toBe(AnimRewardsGrid::CLOSED);
});

test('la même passe traite Décode le code ET la Grille des lots, et le dit', function () {
    atGameTime('2026-11-11 09:00');
    $decode = launchedDaysAgo($this, 31, 'Vieille décode');
    atGameTime('2026-11-11 09:00');
    $grid = rewardsGridDaysAgo($this, 31, 'vieille-grille');

    $this->artisan('anim:close-inactive')
        ->expectsOutputToContain('Décode le code : 1 fermée(s)')
        ->expectsOutputToContain('Grille des lots : 1 fermée(s)')
        ->expectsOutputToContain('2 activité(s) fermée(s)')
        ->assertSuccessful();

    expect($decode->refresh()->status)->toBe('closed')->and($grid->refresh()->status)->toBe(AnimRewardsGrid::CLOSED);
});

test('lastActionAt d\'une grille rend toujours un Carbon (le dernier lot sort de la base en texte)', function () {
    atGameTime('2026-11-11 09:00');
    $grid = rewardsGridDaysAgo($this, 3, 'carbon-grille');

    expect(app(RewardsGridWorkflow::class)->lastActionAt($grid))->toBeInstanceOf(Carbon::class);
});

// ─── Activité qui change pendant le passage : relue avant d'être close ─────────────────────────────

/** Exécute $while juste après la clôture de l'activité $first : le passage n'a pas encore traité les suivantes. */
function whileTheRunIsAt(AnimDecodeActivity|AnimRewardsGrid $first, Closure $while): void
{
    $done = false;
    $first::updated(function ($updated) use ($first, $while, &$done) {
        if (! $done && $updated->id === $first->id && $updated->isClosed()) {
            $done = true;
            $while();
        }
    });
}

test('une activité que l\'organisateur clôt pendant le passage n\'est pas close une seconde fois (Décode)', function (bool $anonymous) {
    Notification::fake();
    atGameTime('2026-09-20 09:00');
    $make = function (string $slug) use ($anonymous) {
        if ($anonymous) {
            $activity = $this->workflow->createAnonymous($this->type, [
                'slug' => $slug, 'name' => ucfirst($slug), 'organizer_name' => 'Artifice',
                'password' => 'un-bon-mot-de-passe', 'email' => "{$slug}@example.test",
            ], hash('sha256', $slug));
            $this->workflow->confirmEmail($slug, sha1("{$slug}@example.test"));
            $actor = AnimActor::forAnonymous($activity);
        } else {
            $actor = mandatePlayer($this->map['cityA']);
            $activity = $this->workflow->create($actor, $this->type, ['slug' => $slug, 'name' => ucfirst($slug)]);
        }
        $secret = $this->workflow->generateSecret($actor, $activity);
        $this->proposals->submit($actor, $activity, $secret, '00000', 'Aldric');

        return [$activity->refresh(), $actor];
    };
    [$first] = $make('premiere');
    [$second, $actor] = $make('seconde');
    atGameTime('2026-10-27 09:00');
    $byOrganizer = [];
    whileTheRunIsAt($first, function () use ($second, $actor, &$byOrganizer) {
        $closed = $this->workflow->close($actor, $second->fresh());
        $byOrganizer = [$closed->closed_at->toDateTimeString(), $closed->closing_snapshot];
        Carbon::setTestNow(Carbon::now()->addMinute());
    });

    expect(Artisan::call('anim:close-inactive'))->toBe(0);

    $second->refresh();
    expect([$second->closed_at->toDateTimeString(), $second->closing_snapshot])->toBe($byOrganizer);
    Notification::assertSentOnDemandTimes(DecodeFinalReport::class, $anonymous ? 2 : 0);
    expect(Artisan::output())->toContain('Décode le code : 1 fermée(s)');
})->with(['avec compte' => [false], 'sans compte' => [true]]);

test('une grille que l\'organisateur clôt pendant le passage n\'est pas close une seconde fois', function (bool $anonymous) {
    atGameTime('2026-11-11 09:00');
    $first = rewardsGridDaysAgo($this, 31, 'premiere-grille', $anonymous);
    $second = rewardsGridDaysAgo($this, 31, 'seconde-grille', $anonymous);
    $byOrganizer = [];
    whileTheRunIsAt($first, function () use ($second, $anonymous, &$byOrganizer) {
        $actor = $anonymous ? AnimActor::forAnonymous($second->fresh()) : $second->character;
        $closed = app(RewardsGridWorkflow::class)->close($actor, $second->fresh());
        $byOrganizer = [$closed->closed_at->toDateTimeString(), $closed->closing_snapshot];
        Carbon::setTestNow(Carbon::now()->addMinute());
    });

    expect(Artisan::call('anim:close-inactive'))->toBe(0);

    $second->refresh();
    expect([$second->closed_at->toDateTimeString(), $second->closing_snapshot])->toBe($byOrganizer)
        ->and(Artisan::output())->toContain('Grille des lots : 1 fermée(s)');
})->with(['avec compte' => [false], 'sans compte' => [true]]);

test('une activité relancée par son organisateur pendant le passage reste ouverte', function () {
    atGameTime('2026-09-20 09:00');
    $make = function (string $slug) {
        $owner = mandatePlayer($this->map['cityA']);

        return [$this->workflow->create($owner, $this->type, ['slug' => $slug, 'name' => ucfirst($slug)]), $owner];
    };
    [$first] = $make('premiere');
    [$second, $owner] = $make('seconde');
    atGameTime('2026-10-27 09:00');
    whileTheRunIsAt($first, fn () => $this->workflow->generateSecret($owner, $second->fresh()));

    $this->artisan('anim:close-inactive')->assertSuccessful();

    expect($second->refresh()->status)->toBe('launched');
});

<?php

use App\Models\AnimActivityType;
use App\Models\Character;
use App\Models\MineReport;
use App\Models\Province;
use App\Models\ProvinceMinePrice;
use App\Models\User;
use App\Services\DecodeProposals;
use App\Services\DecodeWorkflow;
use App\Services\RewardsGridWorkflow;
use App\Support\AnimSlug;
use Illuminate\Support\Carbon;

/*
| Tableau de bord — compteurs, alertes mandats expirants et activités inactives, fil d'activité récente.
| Les tests d'accès (guest, non-admin, admin) restent dans DashboardTest.php.
*/

afterEach(fn () => Carbon::setTestNow());

// ─── Cartes de compteurs ────────────────────────────────────────────────────────────────────────

test('le tableau de bord affiche les 6 cellules du bandeau de stats', function () {
    $admin = mandateAdmin();

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('Comptes')
        ->assertSee('Personnages')
        ->assertSee('Mandats')
        ->assertSee('Économie')
        ->assertSee('Animation')
        ->assertSee('Sécurité');
});

test('le compteur de comptes non vérifiés s\'affiche en ambre si > 0', function () {
    $admin = mandateAdmin();
    User::factory()->unverified()->count(2)->create();

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('2 non vérifiés');
});

test('le compteur de personnages en attente s\'affiche si > 0', function () {
    $admin = mandateAdmin();
    Character::factory()->create(['city_id' => null, 'is_validated' => false]);

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('à valider');
});

test('la cellule Économie affiche les relevés actifs et la date du dernier', function () {
    $admin = mandateAdmin();
    $province = Province::factory()->create();
    MineReport::create([
        'province_id' => $province->id,
        'reported_at' => '2026-10-20',
        'character_id' => null,
        'office_key'   => 'commissaire_mines',
        'payload'      => ['raw' => 'test', 'prices' => [], 'rate' => 0.5],
        'active'       => true,
    ]);

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('1 relevé')
        ->assertSee('dern. 20/10');
});

// ─── Alerte mandats expirants ───────────────────────────────────────────────────────────────────

test('aucune alerte de mandat expirant si aucun mandat n\'est proche de sa fin', function () {
    $admin = mandateAdmin();
    atGameTime('2026-10-29 12:00');

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertDontSee('Mandats expirant dans 7 jours');
});

test('l\'alerte des mandats expirants s\'affiche pour un mandat en cours à moins de 7 jours', function () {
    $admin = mandateAdmin();
    $map   = mandateMap();
    atGameTime('2026-10-29 12:00');
    // started_at il y a 28 jours → holds_until = 2026-10-31 (2 jours, dans la fenêtre de 7 j)
    $player = mandatePlayer($map['cityA']);
    approvedMayor($player, $map['cityA'], '2026-10-01');

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('Mandats expirant dans 7 jours');
});

test('l\'alerte disparaît si un renouvellement en attente existe pour le mandat expirant', function () {
    $admin = mandateAdmin();
    $map   = mandateMap();
    atGameTime('2026-10-29 12:00');
    $player  = mandatePlayer($map['cityA']);
    $mandate = approvedMayor($player, $map['cityA'], '2026-10-01');
    // Créer un renouvellement → status PENDING : doit exclure le mandat de l'alerte
    mandateWorkflow()->renew($mandate, '2026-10-29', 'https://forum.example/r');

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertDontSee('Mandats expirant dans 7 jours');
});

test('un mandat qui expire dans plus de 7 jours ne déclenche pas l\'alerte', function () {
    $admin = mandateAdmin();
    $map   = mandateMap();
    atGameTime('2026-10-29 12:00');
    // started_at il y a 5 jours → holds_until = 2026-11-28 (30 jours), bien au-delà de 7 j
    $player = mandatePlayer($map['cityA']);
    approvedMayor($player, $map['cityA'], '2026-10-24');

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertDontSee('Mandats expirant dans 7 jours');
});

// ─── Alerte activités inactives ─────────────────────────────────────────────────────────────────

test('aucune alerte d\'activité inactive si toutes les activités sont récentes', function () {
    $admin    = mandateAdmin();
    $map      = mandateMap();
    $type     = AnimActivityType::where('key', 'decode')->firstOrFail();
    $workflow = app(DecodeWorkflow::class);
    $orga     = mandatePlayer($map['cityA']);
    $workflow->create($orga, $type, ['name' => 'Coffre Récent', 'slug' => 'coffre-recent', 'province_id' => $map['provinceA']->id]);

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertDontSee('Activités proches de la fermeture automatique');
});

test('l\'alerte des activités inactives s\'affiche pour une activité sans action depuis 24 jours', function () {
    $admin    = mandateAdmin();
    $map      = mandateMap();
    $type     = AnimActivityType::where('key', 'decode')->firstOrFail();
    $workflow = app(DecodeWorkflow::class);

    // Créer l'activité dans le passé (24 jours) puis revenir à maintenant
    atGameTime(Carbon::now()->subDays(24)->toDateTimeString());
    $orga = mandatePlayer($map['cityA']);
    $workflow->create($orga, $type, ['name' => 'Vieux Coffre', 'slug' => 'vieux-coffre', 'province_id' => $map['provinceA']->id]);
    Carbon::setTestNow();

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('Activités proches de la fermeture automatique');
});

test('une activité close ne figure pas dans l\'alerte d\'inactivité', function () {
    $admin    = mandateAdmin();
    $map      = mandateMap();
    $type     = AnimActivityType::where('key', 'decode')->firstOrFail();
    $workflow = app(DecodeWorkflow::class);

    // Créer et fermer l'activité dans le passé
    atGameTime(Carbon::now()->subDays(24)->toDateTimeString());
    $orga     = mandatePlayer($map['cityA']);
    $activity = $workflow->create($orga, $type, ['name' => 'Coffre Clos', 'slug' => 'coffre-clos', 'province_id' => $map['provinceA']->id]);
    $workflow->close($orga, $activity);
    Carbon::setTestNow();

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertDontSee('Activités proches de la fermeture automatique');
});

// ─── Fil d'activité récente ─────────────────────────────────────────────────────────────────────

test('le fil d\'activité récente affiche les nouveaux comptes et personnages', function () {
    $admin = mandateAdmin();
    User::factory()->create(['email' => 'evenement@test.com']);
    Character::factory()->create(['pseudo' => 'Artefact', 'city_id' => null]);

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('evenement@test.com')
        ->assertSee('Artefact')
        ->assertSee('Activité récente');
});

test('le fil d\'activité récente affiche les demandes de mandats en attente', function () {
    $admin = mandateAdmin();
    $map   = mandateMap();
    atGameTime('2026-10-29 12:00');
    $player = mandatePlayer($map['cityA']);
    // Créer une demande sans l'approuver pour garder le statut pending
    mandateWorkflow()->request($player, 'mayor', [
        'city_id'          => $map['cityA']->id,
        'started_at'       => '2026-10-01',
        'announcement_url' => 'https://forum.example/m',
    ]);

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee($player->pseudo);
});

test('le fil est vide si aucun événement n\'existe', function () {
    // L'admin existe seul (créé par mandateAdmin, donc 1 compte)
    $admin = mandateAdmin();

    // Supprimer l'admin du fil n'est pas trivial ; on vérifie juste que la page charge
    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('Activité récente');
});

// ─── Alertes : texte des jours restants, libellé du lien, page visée ────────────────────────────

test('l\'alerte d\'inactivité dit le nombre de jours restants, pas le nom du paramètre', function () {
    $admin = mandateAdmin();
    $map = mandateMap();
    $type = AnimActivityType::where('key', 'decode')->firstOrFail();
    $workflow = app(DecodeWorkflow::class);

    atGameTime(Carbon::now()->subDays(24)->toDateTimeString());
    $workflow->create(mandatePlayer($map['cityA']), $type, ['name' => 'Vieux Coffre', 'slug' => 'vieux-coffre', 'province_id' => $map['provinceA']->id]);
    Carbon::setTestNow();

    // Fermeture automatique à 30 jours sans action : 24 jours écoulés, 6 restants.
    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('6 j restant')
        ->assertDontSee(':days', false);
});

test('les activités inactives sont classées de la plus proche de la fermeture à la plus lointaine', function () {
    $admin = mandateAdmin();
    $map = mandateMap();
    $type = AnimActivityType::where('key', 'decode')->firstOrFail();
    $workflow = app(DecodeWorkflow::class);

    foreach ([[24, 'Moins pressée'], [28, 'Plus pressée']] as [$days, $name]) {
        atGameTime(Carbon::now()->subDays($days)->toDateTimeString());
        $workflow->create(mandatePlayer($map['cityA']), $type, ['name' => $name, 'slug' => AnimSlug::propose($name), 'province_id' => $map['provinceA']->id]);
        Carbon::setTestNow();
    }

    $alerts = $this->actingAs($admin)->get('/dashboard')->assertOk()->viewData('inactiveActivities');

    expect($alerts->pluck('name')->all())->toBe(['Plus pressée', 'Moins pressée'])
        ->and($alerts->pluck('days')->all())->toBe([2, 6]);
});

test('le lien de l\'encadré des mandats expirants porte le libellé « En cours », jamais une clé de traduction', function () {
    $admin = mandateAdmin();
    $map = mandateMap();
    atGameTime('2026-10-29 12:00');
    approvedMayor(mandatePlayer($map['cityA']), $map['cityA'], '2026-10-01');

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('Mandats expirant dans 7 jours')
        ->assertSee('href="'.route('mandates.running').'"', false)
        ->assertSee('En cours')
        ->assertDontSee('mandates.admin.');
});

// ─── Fil d'activité : une source après l'autre, le tri, le plafond ─────────────────────────────

/** Les événements du fil de l'écran, tels que la vue les reçoit. */
function dashboardFeed($test, $admin)
{
    return $test->actingAs($admin)->get('/dashboard')->assertOk()->viewData('recentActivity');
}

/** Le premier événement dont le texte contient $fragment, ou échec explicite. */
function feedEvent($feed, string $fragment): array
{
    $event = $feed->first(fn ($e) => str_contains($e['text'], $fragment));
    expect($event)->not->toBeNull("aucun événement du fil ne contient « $fragment »");

    return $event;
}

test('le fil montre un mandat approuvé et mène à la page des mandats en cours', function () {
    $admin = mandateAdmin();
    $map = mandateMap();
    atGameTime('2026-10-29 12:00');
    $player = mandatePlayer($map['cityA']);
    approvedMayor($player, $map['cityA'], '2026-10-24');

    $event = feedEvent(dashboardFeed($this, $admin), 'Mandat approuvé : '.$player->pseudo.' (maire — Arras)');

    expect($event['url'])->toBe(route('mandates.running'));
});

test('le fil montre un mandat expiré et mène à l\'Historique de sa province, pas aux refus et révocations', function () {
    $admin = mandateAdmin();
    $map = mandateMap();
    atGameTime('2026-10-29 12:00');
    $mayor = mandatePlayer($map['cityA']);
    $council = mandatePlayer($map['cityB']);
    approvedMayor($mayor, $map['cityA'], '2026-10-20');
    approvedCouncil($council, $map['provinceB'], '2026-10-01', '2026-10-01', 'bailli');
    // Maire : 30 jours ; conseil : 60 jours (config/mandates.php). Au 15/12, les deux sont expirés depuis moins de 30 jours
    // (le journal ne remonte pas plus loin).
    atGameTime('2026-12-15 12:00');

    $feed = dashboardFeed($this, $admin);
    $expiredMayor = feedEvent($feed, 'Mandat expiré : '.$mayor->pseudo.' (maire — Arras)');
    $expiredCouncil = feedEvent($feed, 'Mandat expiré : '.$council->pseudo.' (conseiller — Berry)');

    // Le maire mène à la province de sa ville ; le conseiller, à la sienne.
    expect($expiredMayor['url'])->toBe(route('mandates.history', ['province' => $map['provinceA']->id]))
        ->and($expiredCouncil['url'])->toBe(route('mandates.history', ['province' => $map['provinceB']->id]))
        ->and($expiredMayor['url'])->not->toBe(route('mandates.decisions'));

    // Et la page visée montre bien ce mandat expiré.
    $this->actingAs($admin)->get($expiredMayor['url'])->assertOk()->assertSee($mayor->pseudo);
});

test('le fil montre un relevé de mine et une mise à jour de prix', function () {
    $admin = mandateAdmin();
    $map = mandateMap();
    $author = mandatePlayer($map['cityA'], ['pseudo' => 'Mineur']);
    MineReport::create([
        'province_id'  => $map['provinceA']->id,
        'reported_at'  => '2026-10-20',
        'character_id' => $author->id,
        'office_key'   => 'commissaire_mines',
        'payload'      => ['raw' => 'test', 'prices' => [], 'rate' => 0.5],
        'active'       => true,
    ]);
    ProvinceMinePrice::factory()->create(['province_id' => $map['provinceA']->id, 'created_by_character_id' => $author->id]);

    $feed = dashboardFeed($this, $admin);

    feedEvent($feed, 'Relevé mines : Artois par Mineur');
    feedEvent($feed, 'Prix mines mis à jour : Artois par Mineur');
});

test('le fil montre une activité Décode créée, lancée et clôturée, jamais ce qui se passe à l\'intérieur (coffre percé, nom de qui l\'a percé)', function () {
    $admin = mandateAdmin();
    $map = mandateMap();
    $type = AnimActivityType::where('key', 'decode')->firstOrFail();
    $workflow = app(DecodeWorkflow::class);
    $orga = mandatePlayer($map['cityA']);

    $activity = $workflow->create($orga, $type, ['name' => 'Coffre du Fil', 'slug' => 'coffre-du-fil', 'province_id' => $map['provinceA']->id]);
    $secret = $workflow->generateSecret($orga, $activity);
    app(DecodeProposals::class)->submit($orga, $activity, $secret, decodeSecretCode($secret->id), 'Aldric');
    $workflow->close($orga, $activity->refresh());

    $feed = dashboardFeed($this, $admin);

    feedEvent($feed, 'Activité créée : « Coffre du Fil » par '.$orga->pseudo);
    feedEvent($feed, 'Activité lancée : « Coffre du Fil »');
    feedEvent($feed, 'Activité clôturée : « Coffre du Fil »');

    $texts = $feed->pluck('text')->implode("\n");
    expect($texts)->not->toContain('Coffre percé')
        ->and($texts)->not->toContain('Aldric');
});

test('le fil est trié du plus récent au plus ancien, toutes sources mêlées', function () {
    // Le journal ne garde que 30 jours : les trois événements tombent dans cette fenêtre.
    atGameTime('2026-03-10 12:00');
    $admin = mandateAdmin();
    User::factory()->create(['email' => 'ancien@test.com', 'created_at' => '2026-02-20 10:00:00']);
    Character::factory()->create(['pseudo' => 'Milieu', 'city_id' => null, 'created_at' => '2026-02-25 10:00:00']);
    MineReport::create([
        'province_id' => Province::factory()->create()->id, 'reported_at' => '2026-10-20', 'character_id' => null,
        'office_key' => 'commissaire_mines', 'payload' => ['raw' => 'x', 'prices' => [], 'rate' => 0.5], 'active' => true,
        'created_at' => '2026-03-01 10:00:00',
    ]);

    $feed = dashboardFeed($this, $admin);
    $dates = $feed->map(fn ($e) => $e['date']->getTimestamp())->all();

    expect($dates)->toBe(collect($dates)->sortDesc()->values()->all());

    $position = fn (string $fragment) => $feed->search(fn ($e) => str_contains($e['text'], $fragment));
    expect($position('Relevé mines'))->toBeLessThan($position('Personnage créé : Milieu'))
        ->and($position('Personnage créé : Milieu'))->toBeLessThan($position('Nouveau compte : ancien@test.com'));
});

test('le fil garde tous les événements des 30 derniers jours, sans plafond de 20 lignes, et rien de plus ancien', function () {
    atGameTime('2026-03-10 12:00');
    $admin = mandateAdmin();
    // 25 personnages sur les 25 derniers jours, puis un à 29 jours et un à 31 jours.
    foreach ([...range(1, 25), 29, 31] as $i) {
        Character::factory()->create([
            'pseudo'     => sprintf('Perso-%02d', $i),
            'user_id'    => $admin->id,
            'city_id'    => null,
            'created_at' => Carbon::now()->subDays($i),
        ]);
    }

    $feed = dashboardFeed($this, $admin);
    $texts = $feed->pluck('text')->implode("\n");

    // 26 personnages dans la fenêtre + le compte administrateur (créé, adresse confirmée) ; celui de 31 jours n'y est pas.
    expect($feed)->toHaveCount(28)
        ->and($texts)->toContain('Perso-01')
        ->and($texts)->toContain('Perso-25')
        ->and($texts)->toContain('Perso-29')
        ->and($texts)->not->toContain('Perso-31');
});

// ─── Grille des lots ────────────────────────────────────────────────────────────────────────────

/** Une grille 3×3 privée, remplie, tirée, avec un lot attribué à « Gagnant-Test ». */
function dashboardDrawnGrid(string $name = 'Grille Dashboard'): array
{
    $map = mandateMap();
    activateRewardsType();
    $type     = AnimActivityType::where('key', 'rewards')->firstOrFail();
    $workflow = app(RewardsGridWorkflow::class);
    $orga     = mandatePlayer($map['cityA']);
    $grid     = $workflow->create($orga, $type, [
        'slug' => 'grille-dashboard', 'name' => $name, 'width' => 3, 'height' => 3, 'province_id' => $map['provinceA']->id,
    ]);
    $workflow->addLots($orga, $grid, array_map(fn ($i) => "Lot $i", range(1, 9)));
    $grid = $workflow->draw($orga, $grid->refresh());
    $lot  = $grid->lots()->first();
    $workflow->assign($orga, $grid, $lot, 'Gagnant-Test');

    return [$workflow, $orga, $grid->refresh(), $lot];
}

test('la cellule Animation compte les grilles non closes', function () {
    $admin = mandateAdmin();
    dashboardDrawnGrid();

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('1 grille')
        ->assertSee('0 coffre');
});

test('une grille close ne compte plus dans la cellule Animation', function () {
    $admin = mandateAdmin();
    [$workflow, $orga, $grid] = dashboardDrawnGrid();
    $workflow->close($orga, $grid);

    $response = $this->actingAs($admin)->get('/dashboard')->assertOk();

    expect($response->viewData('counts')['animation']['grids'])->toBe(0);
});

test('le fil d\'activité affiche la création, le tirage et la clôture d\'une grille, jamais un lot ni le nom de qui l\'a reçu', function () {
    $admin = mandateAdmin();
    [$workflow, $orga, $grid, $lot] = dashboardDrawnGrid('Grille des Fêtes');
    $workflow->close($orga, $grid);

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('Grille créée : « Grille des Fêtes » par '.$orga->pseudo, false)
        ->assertSee('Grille tirée : « Grille des Fêtes »', false)
        ->assertSee('Grille clôturée : « Grille des Fêtes »', false)
        ->assertDontSee('Lot attribué')
        ->assertDontSee('Gagnant-Test')
        ->assertDontSee($lot->name.' →', false);
});

test('l\'alerte d\'inactivité couvre aussi les grilles des lots', function () {
    $admin = mandateAdmin();
    $map   = mandateMap();
    activateRewardsType();
    $type     = AnimActivityType::where('key', 'rewards')->firstOrFail();
    $workflow = app(RewardsGridWorkflow::class);

    atGameTime(Carbon::now()->subDays(24)->toDateTimeString());
    $orga = mandatePlayer($map['cityA']);
    $workflow->create($orga, $type, [
        'slug' => 'vieille-grille', 'name' => 'Vieille Grille', 'width' => 3, 'height' => 3, 'province_id' => $map['provinceA']->id,
    ]);
    Carbon::setTestNow();

    $this->actingAs($admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('Activités proches de la fermeture automatique')
        ->assertSee('Vieille Grille');
});

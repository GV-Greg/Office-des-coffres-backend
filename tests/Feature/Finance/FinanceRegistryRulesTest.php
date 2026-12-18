<?php

use App\Models\Character;
use App\Models\CouncilMandate;
use App\Models\FinanceReport;
use App\Models\LivestockBirth;
use App\Models\ProvinceFeedPrice;
use App\Support\MandateCalendar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;

/*
| Registre financier, lot 2, côté serveur : qui lit (règle 1), ce que lit un titulaire en fonction (règle 2), jamais un auteur ni un
| bilan remplacé (règle 3), les anciens titulaires (règle 4). Deux provinces : Artois (province lue, bailli et dirigeant en fonction
| depuis le 03/05/2026) et Berry (entrés en fonction le 06/05/2026, pour que « leur » entrée en fonction compte). Montants inventés.
*/

beforeEach(function () {
    Notification::fake();
    $this->map = mandateMap();
    $this->artois = $this->map['provinceA'];
    $this->berry = $this->map['provinceB'];

    [$this->baillia, $this->mandateA] = rulesHolder($this, $this->artois, 'bailli', 'Intendant Aurore', '2026-05-01', '2026-05-03');
    [$this->comtea, $this->comteMandateA] = rulesHolder($this, $this->artois, 'leader', 'Comte Aurore', '2026-05-01', '2026-05-03');
    [$this->baillib, $this->mandateB] = rulesHolder($this, $this->berry, 'bailli', 'Intendant Bruine', '2026-05-04', '2026-05-06');
    [$this->comteb, $this->comteMandateB] = rulesHolder($this, $this->berry, 'leader', 'Comte Bruine', '2026-05-04', '2026-05-06');
    atGameTime('2026-05-10 12:00');
});

afterEach(fn () => Carbon::setTestNow());

/** Un titulaire d'un poste, entré en fonction le jour dit ; l'horloge revient ensuite à la même heure fixe (10/05/2026). */
function rulesHolder(object $t, $province, string $office, string $pseudo, string $startedAt, ?string $inOffice): array
{
    atGameTime(($inOffice ?? $startedAt).' 12:00');
    $character = mandatePlayer($t->map['cityB'], ['pseudo' => $pseudo]);
    $mandate = approvedCouncil($character, $province, $startedAt, $inOffice, $office);
    atGameTime('2026-05-10 12:00');

    return [$character, $mandate];
}

function rulesUrl(Character $character, string $suffix = ''): string
{
    Passport::actingAs($character->user);

    return "/api/v1/characters/{$character->id}/finance".$suffix;
}

/** Un bilan inventé, cohérent ; `$label` permet de reconnaître sa province dans la réponse. */
function rulesPayload(int $treasury, string $label = 'Ventes'): array
{
    return [
        'lang' => 'fr',
        'sections' => [
            'products' => ['accounts' => [['number' => '701', 'label' => $label, 'cents' => 125000]], 'total' => 125000],
            'expenses' => ['accounts' => [['number' => '601', 'label' => 'Achats sur le marché', 'cents' => 110050]], 'total' => 110050],
            'fluctuations' => ['accounts' => [['number' => '53', 'label' => 'Caisse', 'cents' => 14950]], 'total' => 14950],
        ],
        'treasury' => $treasury,
        'livestock' => null,
        'parser' => 1,
    ];
}

function rulesReport($province, string $day, int $treasury, string $label = 'Ventes', array $attributes = [], ?Character $author = null): FinanceReport
{
    return FinanceReport::create([
        'province_id' => $province->id,
        'reported_on' => $day,
        'character_id' => $author?->id,
        'payload' => rulesPayload($treasury, $label),
    ] + $attributes);
}

function rulesBirth($province, string $day, string $species = 'pig'): LivestockBirth
{
    return LivestockBirth::create([
        'province_id' => $province->id, 'born_on' => $day,
        'payload' => ['species' => $species, 'ingredient' => 'wheat', 'quantity' => 2, 'taken' => 3, 'wasted' => 0],
    ]);
}

function rulesPrice($province, string $from, int $wheat): ProvinceFeedPrice
{
    return ProvinceFeedPrice::create(['province_id' => $province->id, 'effective_from' => $from, 'price_wheat' => $wheat]);
}

/** Les jours (`day`) d'une liste de la réponse. */
function rulesDays(array $items, string $key = 'day'): array
{
    return collect($items)->pluck($key)->all();
}

/** Toutes les clés d'un document JSON, à tous les niveaux. */
function rulesKeys(mixed $data): array
{
    $keys = [];
    foreach ((array) $data as $key => $value) {
        if (is_string($key)) {
            $keys[] = $key;
        }
        if (is_array($value)) {
            $keys = array_merge($keys, rulesKeys($value));
        }
    }

    return $keys;
}

/** Aucune clé d'auteur, aucun nom ni courriel d'un personnage cité, aucune version du lecteur. */
function rulesAssertAnonymous($response, array $people): void
{
    $forbidden = ['character_id', 'character', 'user_id', 'user', 'author', 'reported_by', 'recorded_by', 'parser', 'replaced_by_id', 'replaced_at', 'email', 'pseudo'];
    expect(array_intersect($forbidden, rulesKeys($response->json())))->toBe([]);
    $content = $response->getContent();
    foreach ($people as $person) {
        $names = array_filter([$person->pseudo, $person->user->email, $person->user->name], fn ($value) => is_string($value) && $value !== '');
        expect($names)->not->toBe([]);
        foreach ($names as $name) {
            expect($content)->not->toContain($name);
        }
    }
}

/** Avance l'horloge bien après la fin des quatre mandats ; rend le jour du jeu où chaque mandat a pris fin. */
function rulesJump(object $t): array
{
    $last = max($t->mandateA->valid_until, $t->mandateB->valid_until);
    Carbon::setTestNow($last->copy()->addDays(60));

    return [
        'artois' => MandateCalendar::gameDayOf($t->mandateA->fresh()->holds_until),
        'berry' => MandateCalendar::gameDayOf($t->mandateB->fresh()->holds_until),
    ];
}

function rulesShift(string $day, int $days): string
{
    return Carbon::parse($day)->addDays($days)->toDateString();
}

// ─── Règle 1 : qui lit ─────────────────────────────────────────────────────────────────

test('le bailli et le dirigeant lisent le registre de LEUR province, jamais un jour, une naissance ni un prix de l\'autre', function () {
    rulesReport($this->artois, '2026-05-09', 209001, 'Ventes Artois');
    rulesReport($this->artois, '2026-05-02', 202001, 'Ventes Artois');
    rulesReport($this->berry, '2026-05-08', 308001, 'Ventes Berry');
    rulesReport($this->berry, '2026-05-04', 304001, 'Ventes Berry');
    rulesBirth($this->artois, '2026-05-08', 'pig');
    rulesBirth($this->berry, '2026-05-07', 'cow');
    rulesPrice($this->artois, '2025-10-01', 12);
    rulesPrice($this->berry, '2025-10-02', 99);

    foreach ([$this->baillia, $this->comtea] as $reader) {
        $registry = $this->getJson(rulesUrl($reader, '/registry'))->assertOk()->assertJsonPath('province.id', $this->artois->id);
        expect(rulesDays($registry->json('days')))->toBe(['2026-05-09', '2026-05-02'])
            ->and(rulesDays($registry->json('births'), 'born_on'))->toBe(['2026-05-08'])
            ->and(rulesDays($registry->json('prices'), 'effective_from'))->toBe(['2025-10-01'])
            ->and($registry->getContent())->not->toContain('Berry')->not->toContain('308001')->not->toContain('cow');
        // Le 07/05, seule Berry a une naissance ; le 08/05, seule Berry a un bilan : rien de cela n'est servi à Artois.
        $this->getJson(rulesUrl($reader, '/registry/days/2026-05-07'))->assertOk()->assertJsonPath('report', null)->assertJsonPath('births', [])
            ->assertJsonPath('previous', null);
        $eighth = $this->getJson(rulesUrl($reader, '/registry/days/2026-05-08'))->assertOk()->assertJsonPath('report', null);
        expect(rulesDays($eighth->json('births'), 'born_on'))->toBe(['2026-05-08'])->and($eighth->json('births.0.species'))->toBe('pig');
    }

    foreach ([$this->baillib, $this->comteb] as $reader) {
        $registry = $this->getJson(rulesUrl($reader, '/registry'))->assertOk()->assertJsonPath('province.id', $this->berry->id);
        expect(rulesDays($registry->json('days')))->toBe(['2026-05-08', '2026-05-04'])
            ->and(rulesDays($registry->json('births'), 'born_on'))->toBe(['2026-05-07'])
            ->and(rulesDays($registry->json('prices'), 'effective_from'))->toBe(['2025-10-02'])
            ->and($registry->getContent())->not->toContain('Artois')->not->toContain('209001')->not->toContain('pig');

        // Le jour où seule l'autre province a un bilan : rien, ni le bilan, ni sa veille, ni ses naissances, ni ses prix.
        $day = $this->getJson(rulesUrl($reader, '/registry/days/2026-05-09'))->assertOk();
        expect($day->json('report'))->toBeNull()
            ->and($day->json('previous.report.treasury'))->toBe(308001)
            ->and($day->getContent())->not->toContain('209001')->not->toContain('Ventes Artois')
            ->and(rulesDays($day->json('prices'), 'effective_from'))->toBe(['2025-10-02']);
        $this->getJson(rulesUrl($reader, '/registry/days/2026-05-08'))->assertOk()->assertJsonPath('births', []);
    }
});

test('un mandat demandé, ou validé mais pas encore entré en fonction, ne lit rien ; le titulaire en fonction, si', function () {
    atGameTime('2026-05-09 12:00');
    $asked = mandatePlayer($this->map['cityB'], ['pseudo' => 'Candidat']);
    mandateWorkflow()->request($asked, 'council', [
        'province_id' => $this->artois->id, 'started_at' => '2026-05-09', 'council_office_key' => 'bailli', 'announcement_url' => 'https://forum.example/conseil',
    ]);
    $elected = mandatePlayer($this->map['cityB'], ['pseudo' => 'Elu']);
    approvedCouncil($elected, $this->artois, '2026-05-09', null, 'leader');
    atGameTime('2026-05-10 12:00');
    rulesReport($this->artois, '2026-05-09', 1);

    foreach ([$asked, $elected] as $notYet) {
        $this->getJson(rulesUrl($notYet))->assertOk()->assertJsonPath('read', null);
        $this->getJson(rulesUrl($notYet, '/registry'))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');
        $this->getJson(rulesUrl($notYet, '/registry/days/2026-05-09'))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');
    }

    $this->getJson(rulesUrl($this->baillia))->assertOk()->assertJsonPath('read.id', $this->artois->id);
    $this->getJson(rulesUrl($this->baillia, '/registry'))->assertOk();
});

test('un autre poste ou aucun poste : 403 finance_not_reader sur les trois adresses ; autre compte 404 ; sans jeton 401', function () {
    $others = [];
    foreach (['commissaire_mines', 'capitaine', 'commissaire_commerce'] as $office) {
        $others[$office] = rulesHolder($this, $this->artois, $office, 'Poste '.$office, '2026-05-01', '2026-05-03')[0];
    }
    $others['sans poste'] = mandatePlayer($this->map['cityB'], ['pseudo' => 'Passant']);
    rulesReport($this->artois, '2026-05-09', 1);

    foreach ($others as $other) {
        $this->getJson(rulesUrl($other))->assertOk()->assertJsonPath('read', null)->assertJsonPath('past_mandates', []);
        foreach (['/registry', '/registry/days/2026-05-09', "/mandates/{$this->mandateA->id}"] as $suffix) {
            $this->getJson(rulesUrl($other, $suffix))->assertForbidden()->assertJsonPath('code', 'finance_not_reader')
                ->assertJsonPath('messages.fr', __('finance.api.finance_not_reader', [], 'fr'))
                ->assertJsonPath('messages.en', __('finance.api.finance_not_reader', [], 'en'));
        }
    }
    // Témoin : le même appel par le bailli passe.
    $this->getJson(rulesUrl($this->baillia, '/registry/days/2026-05-09'))->assertOk();

    $urls = ['', '/registry', '/registry/days/2026-05-09', "/mandates/{$this->mandateA->id}"];
    Passport::actingAs($this->comteb->user);
    foreach ($urls as $suffix) {
        $this->getJson("/api/v1/characters/{$this->baillia->id}/finance".$suffix)->assertNotFound();
    }
    $this->app['auth']->forgetGuards();
    foreach ($urls as $suffix) {
        $this->getJson("/api/v1/characters/{$this->baillia->id}/finance".$suffix)->assertUnauthorized();
    }
});

test('les deux messages de refus existent en français et en anglais', function () {
    foreach (['finance.api.finance_not_reader', 'finance.api.finance_outside_term'] as $key) {
        expect(__($key, [], 'fr'))->not->toBe($key)->and(__($key, [], 'en'))->not->toBe($key)->and(__($key, [], 'en'))->not->toBe(__($key, [], 'fr'));
    }
});

test('le dirigeant lit mais n\'inscrit toujours rien ; le bailli, lui, inscrit', function () {
    $body = ['reported_on' => '2026-05-09', 'report' => rulesPayload(1)];

    $this->postJson(rulesUrl($this->comtea, '/reports'), $body)->assertForbidden();
    expect(FinanceReport::count())->toBe(0);
    $this->getJson(rulesUrl($this->comtea, '/registry'))->assertOk();

    $this->postJson(rulesUrl($this->baillia, '/reports'), $body)->assertCreated();
    expect(FinanceReport::count())->toBe(1);
    $this->getJson(rulesUrl($this->comtea, '/registry'))->assertOk()->assertJsonCount(1, 'days');
});

// ─── Règle 2 : ce que lit un titulaire en fonction ─────────────────────────────────────

test('days : tous les jours de la province depuis toujours, avant le mandat compris, du plus récent au plus ancien, en résumé', function () {
    foreach (['2024-01-15', '2025-11-02', '2026-05-01', '2026-05-02', '2026-05-03', '2026-05-09'] as $i => $day) {
        rulesReport($this->artois, $day, 1000 + $i, 'Ventes Artois');
    }
    rulesReport($this->berry, '2026-05-05', 777, 'Ventes Berry');

    foreach ([$this->baillia, $this->comtea] as $reader) {
        $registry = $this->getJson(rulesUrl($reader, '/registry'))->assertOk();
        expect(rulesDays($registry->json('days')))->toBe(['2026-05-09', '2026-05-03', '2026-05-02', '2026-05-01', '2025-11-02', '2024-01-15'])
            ->and($registry->json('days.0'))->toBe(['day' => '2026-05-09', 'treasury' => 1005, 'totals' => ['products' => 125000, 'expenses' => 110050, 'fluctuations' => 14950]])
            ->and($registry->getContent())->not->toContain('777');
    }
});

test('reports et births : seulement à partir de la veille de L\'entrée en fonction du lecteur', function () {
    foreach (['2026-05-01', '2026-05-02', '2026-05-04', '2026-05-05', '2026-05-09'] as $day) {
        rulesReport($this->artois, $day, 500, 'Ventes Artois');
        rulesReport($this->berry, $day, 600, 'Ventes Berry');
    }
    foreach (['2026-05-01', '2026-05-02', '2026-05-04', '2026-05-05', '2026-05-09'] as $day) {
        rulesBirth($this->artois, $day, 'pig');
        rulesBirth($this->berry, $day, 'cow');
    }

    // Artois : en fonction le 03/05, détail depuis le 02/05.
    foreach ([$this->baillia, $this->comtea] as $reader) {
        $registry = $this->getJson(rulesUrl($reader, '/registry'))->assertOk()->assertJsonPath('detail_from', '2026-05-02');
        expect(rulesDays($registry->json('days')))->toBe(['2026-05-09', '2026-05-05', '2026-05-04', '2026-05-02', '2026-05-01'])
            ->and(rulesDays($registry->json('reports')))->toBe(['2026-05-09', '2026-05-05', '2026-05-04', '2026-05-02'])
            ->and(rulesDays($registry->json('births'), 'born_on'))->toBe(['2026-05-09', '2026-05-05', '2026-05-04', '2026-05-02']);
    }
    // Berry : en fonction le 06/05, détail depuis le 05/05 — pas celui d'Artois.
    foreach ([$this->baillib, $this->comteb] as $reader) {
        $registry = $this->getJson(rulesUrl($reader, '/registry'))->assertOk()->assertJsonPath('detail_from', '2026-05-05');
        expect(rulesDays($registry->json('days')))->toBe(['2026-05-09', '2026-05-05', '2026-05-04', '2026-05-02', '2026-05-01'])
            ->and(rulesDays($registry->json('reports')))->toBe(['2026-05-09', '2026-05-05'])
            ->and(rulesDays($registry->json('births'), 'born_on'))->toBe(['2026-05-09', '2026-05-05']);
    }
});

test('mid_at, end_at, ended_at et read_only d\'un titulaire en fonction', function () {
    $this->getJson(rulesUrl($this->baillia, '/registry'))->assertOk()
        ->assertJsonPath('read_only', false)->assertJsonPath('today', '2026-05-10')
        ->assertJsonPath('mandate.id', $this->mandateA->id)->assertJsonPath('mandate.in_office_from', '2026-05-03')
        ->assertJsonPath('mandate.mid_at', '2026-06-02')->assertJsonPath('mandate.end_at', '2026-07-02')->assertJsonPath('mandate.ended_at', null);
    $this->getJson(rulesUrl($this->comtea, '/registry'))->assertOk()
        ->assertJsonPath('read_only', false)->assertJsonPath('mandate.id', $this->comteMandateA->id)
        ->assertJsonPath('mandate.mid_at', '2026-06-02')->assertJsonPath('mandate.end_at', '2026-07-02')->assertJsonPath('mandate.ended_at', null);
    // Les dates sont celles de SON entrée en fonction.
    $this->getJson(rulesUrl($this->baillib, '/registry'))->assertOk()
        ->assertJsonPath('mandate.in_office_from', '2026-05-06')->assertJsonPath('mandate.mid_at', '2026-06-05')
        ->assertJsonPath('mandate.end_at', '2026-07-05')->assertJsonPath('mandate.ended_at', null)->assertJsonPath('read_only', false);
});

test('un jour antérieur au détail se lit en entier : bilan, veille, naissances et prix du jour ; sans bilan, report nul', function () {
    rulesReport($this->artois, '2025-11-01', 100, 'Ventes veille');
    rulesReport($this->artois, '2025-11-02', 300, 'Ventes du jour');
    rulesBirth($this->artois, '2025-11-01', 'cow');
    rulesBirth($this->artois, '2025-11-02', 'pig');
    rulesBirth($this->artois, '2025-11-03', 'goat');
    rulesPrice($this->artois, '2025-10-01', 12);
    rulesPrice($this->artois, '2025-11-02', 15);
    rulesPrice($this->artois, '2025-11-03', 20);

    foreach ([$this->baillia, $this->comtea] as $reader) {
        $day = $this->getJson(rulesUrl($reader, '/registry/days/2025-11-02'))->assertOk()
            ->assertJsonPath('day', '2025-11-02')
            ->assertJsonPath('report.treasury', 300)->assertJsonPath('report.sections.products.accounts.0.label', 'Ventes du jour')
            ->assertJsonPath('report.sections.expenses.total', 110050)
            ->assertJsonPath('previous.day', '2025-11-01')->assertJsonPath('previous.report.treasury', 100);
        expect(rulesDays($day->json('births'), 'born_on'))->toBe(['2025-11-02'])
            ->and($day->json('births.0.species'))->toBe('pig')
            ->and(rulesDays($day->json('prices'), 'effective_from'))->toBe(['2025-11-02', '2025-10-01']);
    }

    // Un jour sans bilan : report nul, la veille inscrite reste servie ; sans veille inscrite, previous nul.
    $this->getJson(rulesUrl($this->baillia, '/registry/days/2025-11-03'))->assertOk()
        ->assertJsonPath('report', null)->assertJsonPath('previous.report.treasury', 300);
    $this->getJson(rulesUrl($this->baillia, '/registry/days/2025-10-15'))->assertOk()
        ->assertJsonPath('report', null)->assertJsonPath('previous', null)->assertJsonPath('births', []);
    // Le jour d'entrée en fonction et la veille se lisent aussi par cette adresse.
    rulesReport($this->artois, '2026-05-02', 202);
    $this->getJson(rulesUrl($this->baillia, '/registry/days/2026-05-02'))->assertOk()->assertJsonPath('report.treasury', 202);
});

test('un jour impossible est refusé finance_outside_term (422) ; aujourd\'hui est permis', function () {
    rulesReport($this->artois, '2026-05-10', 1010);

    foreach (['2026-02-30', '2026-13-01', '2026-04-31'] as $date) {
        $this->getJson(rulesUrl($this->baillia, '/registry/days/'.$date))->assertUnprocessable()->assertJsonPath('code', 'finance_outside_term')
            ->assertJsonPath('messages.fr', __('finance.api.finance_outside_term', [], 'fr'))
            ->assertJsonPath('messages.en', __('finance.api.finance_outside_term', [], 'en'));
    }
    // Témoin : aujourd'hui (10/05/2026) se lit.
    $this->getJson(rulesUrl($this->baillia, '/registry/days/2026-05-10'))->assertOk()->assertJsonPath('report.treasury', 1010);
});

test('un jour à venir est refusé finance_outside_term (422)', function () {
    // Règle de Greg (règle 2) : « un jour à venir : refus finance_outside_term (422) ». Aujourd'hui = 10/05/2026.
    foreach ([$this->baillia, $this->comtea] as $reader) {
        $this->getJson(rulesUrl($reader, '/registry/days/2026-05-10'))->assertOk();
        $this->getJson(rulesUrl($reader, '/registry/days/2026-05-11'))->assertUnprocessable()->assertJsonPath('code', 'finance_outside_term');
        $this->getJson(rulesUrl($reader, '/registry/days/2027-01-01'))->assertUnprocessable()->assertJsonPath('code', 'finance_outside_term');
    }
});

// ─── Règle 3 : jamais un auteur, jamais un bilan remplacé ──────────────────────────────

test('aucune lecture en fonction ne nomme qui a inscrit, ni ne livre la version du lecteur', function () {
    $writer = $this->baillia;
    foreach (['2025-11-01', '2025-11-02', '2026-05-02', '2026-05-09'] as $day) {
        rulesReport($this->artois, $day, 100, 'Ventes', author: $writer);
    }
    LivestockBirth::create([
        'province_id' => $this->artois->id, 'born_on' => '2026-05-08', 'character_id' => $writer->id,
        'payload' => ['species' => 'pig', 'ingredient' => 'wheat', 'quantity' => 2, 'taken' => 3, 'wasted' => 0],
    ]);
    rulesPrice($this->artois, '2025-10-01', 12);
    $people = [$this->baillia, $this->comtea];

    $read = [];
    foreach ([$this->baillia, $this->comtea] as $reader) {
        $read[] = $this->getJson(rulesUrl($reader))->assertOk();
        $read[] = $this->getJson(rulesUrl($reader, '/registry'))->assertOk();
        $read[] = $this->getJson(rulesUrl($reader, '/registry/days/2025-11-02'))->assertOk()->assertJsonPath('report.treasury', 100);
        $read[] = $this->getJson(rulesUrl($reader, '/registry/days/2026-05-09'))->assertOk()->assertJsonPath('report.treasury', 100);
    }
    foreach ($read as $response) {
        rulesAssertAnonymous($response, $people);
    }
    // Les bilans servis existent bien (la vérification porte sur du contenu).
    expect($read[1]->json('reports'))->toHaveCount(2)->and($read[1]->json('births'))->toHaveCount(1);
});

test('un bilan remplacé n\'est jamais servi : ni dans les jours, ni dans le détail, ni comme veille, ni en jour entier', function () {
    $oldAuthor = mandatePlayer($this->map['cityB'], ['pseudo' => 'Ancien Scribe']);
    foreach (['2025-11-01', '2025-11-02', '2026-05-09'] as $day) {
        $old = rulesReport($this->artois, $day, 111, 'Ancien libellé', ['active' => null], $oldAuthor);
        $current = rulesReport($this->artois, $day, 222, 'Libellé en place', author: $this->baillia);
        $old->update(['replaced_by_id' => $current->id, 'replaced_at' => Carbon::now()]);
    }
    // Témoin : un jour sans remplacement.
    rulesReport($this->artois, '2026-05-02', 333, 'Libellé en place');

    foreach ([$this->baillia, $this->comtea] as $reader) {
        $registry = $this->getJson(rulesUrl($reader, '/registry'))->assertOk();
        expect(rulesDays($registry->json('days')))->toBe(['2026-05-09', '2026-05-02', '2025-11-02', '2025-11-01'])
            ->and(collect($registry->json('days'))->pluck('treasury')->all())->toBe([222, 333, 222, 222])
            ->and(rulesDays($registry->json('reports')))->toBe(['2026-05-09', '2026-05-02'])
            ->and(collect($registry->json('reports'))->pluck('report.treasury')->all())->toBe([222, 333])
            ->and($registry->getContent())->not->toContain('Ancien libellé');

        $day = $this->getJson(rulesUrl($reader, '/registry/days/2025-11-02'))->assertOk()
            ->assertJsonPath('report.treasury', 222)->assertJsonPath('previous.report.treasury', 222);
        expect($day->getContent())->not->toContain('Ancien libellé');
        rulesAssertAnonymous($registry, [$oldAuthor]);
        rulesAssertAnonymous($day, [$oldAuthor]);
    }
});

// ─── Règle 4 : anciens titulaires ──────────────────────────────────────────────────────

test('un ancien bailli et un ancien dirigeant figurent dans past_mandates, avec leur poste dans les deux langues', function () {
    $this->getJson(rulesUrl($this->baillia))->assertOk()->assertJsonPath('past_mandates', [])->assertJsonPath('read.id', $this->artois->id);
    rulesJump($this);

    $expected = [
        [$this->baillia, $this->mandateA, $this->artois, 'bailli', '2026-05-03'],
        [$this->comtea, $this->comteMandateA, $this->artois, 'leader', '2026-05-03'],
        [$this->baillib, $this->mandateB, $this->berry, 'bailli', '2026-05-06'],
        [$this->comteb, $this->comteMandateB, $this->berry, 'leader', '2026-05-06'],
    ];
    foreach ($expected as [$who, $mandate, $province, $office, $from]) {
        $show = $this->getJson(rulesUrl($who))->assertOk()->assertJsonPath('read', null)->assertJsonCount(1, 'past_mandates')
            ->assertJsonPath('past_mandates.0.id', $mandate->id)
            ->assertJsonPath('past_mandates.0.province.id', $province->id)->assertJsonPath('past_mandates.0.province.name', $province->province_name)
            ->assertJsonPath('past_mandates.0.office_key', $office)
            ->assertJsonPath('past_mandates.0.office_label.fr', __("mandates.offices.{$office}", [], 'fr'))
            ->assertJsonPath('past_mandates.0.office_label.en', __("mandates.offices.{$office}", [], 'en'))
            ->assertJsonPath('past_mandates.0.in_office_from', $from);
        expect($show->json('past_mandates.0.holds_until'))->toBe(MandateCalendar::gameDayOf($mandate->fresh()->holds_until))
            ->and($show->json('past_mandates.0.holds_until'))->toMatch('/^\d{4}-\d{2}-\d{2}$/');
    }
    // Les libellés fr et en d'un bailli sont bien deux libellés.
    $label = $this->getJson(rulesUrl($this->baillia))->json('past_mandates.0.office_label');
    expect($label['fr'])->not->toBe($label['en'])->and($label['fr'])->not->toBe('')->and($label['en'])->not->toBe('');
});

test('un ancien titulaire relit son mandat en lecture seule, de l\'entrée en fonction au jour de fin EXCLU, rien avant ni après', function () {
    // Avant le saut : un jour de la veille de l'entrée en fonction existe aussi pour les deux provinces.
    $ended = rulesJump($this);
    foreach (['artois' => [$this->artois, '2026-05-03', 'Artois'], 'berry' => [$this->berry, '2026-05-06', 'Berry']] as $key => [$province, $from, $name]) {
        $end = $ended[$key];
        $lastDay = rulesShift($end, -1);
        foreach ([rulesShift($from, -1), $from, $lastDay, $end, rulesShift($end, 1)] as $i => $day) {
            rulesReport($province, $day, 1000 + $i, "Ventes {$name}");
            rulesBirth($province, $day, $name === 'Artois' ? 'pig' : 'cow');
        }
        rulesPrice($province, $lastDay, 40);
        rulesPrice($province, $end, 50);
        rulesPrice($province, rulesShift($end, 5), 60);
    }

    $cases = [
        [$this->baillia, $this->mandateA, 'artois', '2026-05-03', 'Berry', 'cow'],
        [$this->comtea, $this->comteMandateA, 'artois', '2026-05-03', 'Berry', 'cow'],
        [$this->baillib, $this->mandateB, 'berry', '2026-05-06', 'Artois', 'pig'],
        [$this->comteb, $this->comteMandateB, 'berry', '2026-05-06', 'Artois', 'pig'],
    ];
    foreach ($cases as [$who, $mandate, $key, $from, $otherName, $otherSpecies]) {
        $end = $ended[$key];
        $lastDay = rulesShift($end, -1);
        $past = $this->getJson(rulesUrl($who, "/mandates/{$mandate->id}"))->assertOk()
            ->assertJsonPath('read_only', true)->assertJsonPath('mandate.id', $mandate->id)
            ->assertJsonPath('mandate.in_office_from', $from)->assertJsonPath('mandate.ended_at', $end)
            ->assertJsonPath('detail_from', $from)->assertJsonPath('today', MandateCalendar::today());

        expect($end)->toBeGreaterThan($from)
            ->and(rulesDays($past->json('days')))->toBe([$lastDay, $from])
            ->and(rulesDays($past->json('reports')))->toBe([$lastDay, $from])
            ->and(rulesDays($past->json('births'), 'born_on'))->toBe([$lastDay, $from])
            ->and(rulesDays($past->json('prices'), 'effective_from'))->toContain($lastDay)->not->toContain($end)->not->toContain(rulesShift($end, 5))
            ->and($past->getContent())->not->toContain($otherName)->not->toContain($otherSpecies);
    }
});

test('un ancien titulaire ne lit rien d\'un mandat qui n\'est pas le sien, révoqué, en cours ou d\'un autre poste', function () {
    // En cours : le mandat du bailli, lu par l'adresse des mandats passés, est refusé ; témoin, le registre passe.
    $this->getJson(rulesUrl($this->baillia, '/registry'))->assertOk();
    $this->getJson(rulesUrl($this->baillia, "/mandates/{$this->mandateA->id}"))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');
    $this->getJson(rulesUrl($this->comtea, "/mandates/{$this->comteMandateA->id}"))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');

    [$commissaire, $commissaireMandate] = rulesHolder($this, $this->artois, 'commissaire_mines', 'Commissaire Passé', '2026-05-01', '2026-05-03');
    $this->mandateA->refresh();
    rulesJump($this);

    // Témoin : chacun lit le sien.
    $this->getJson(rulesUrl($this->baillia, "/mandates/{$this->mandateA->id}"))->assertOk();
    $this->getJson(rulesUrl($this->comtea, "/mandates/{$this->comteMandateA->id}"))->assertOk();

    // Le mandat d'un autre personnage : de la même province, comme d'une autre.
    $this->getJson(rulesUrl($this->comtea, "/mandates/{$this->mandateA->id}"))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');
    $this->getJson(rulesUrl($this->baillia, "/mandates/{$this->comteMandateA->id}"))->assertForbidden();
    $this->getJson(rulesUrl($this->baillib, "/mandates/{$this->mandateA->id}"))->assertForbidden();
    $this->getJson(rulesUrl($this->comteb, "/mandates/{$this->comteMandateA->id}"))->assertForbidden();
    // Un mandat d'un autre poste : absent de la liste, refusé.
    $this->getJson(rulesUrl($commissaire))->assertOk()->assertJsonPath('past_mandates', []);
    $this->getJson(rulesUrl($commissaire, "/mandates/{$commissaireMandate->id}"))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');
    // Un mandat qui n'existe pas : 403, pas 404.
    $this->getJson(rulesUrl($this->baillia, '/mandates/987654'))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');

    // Un mandat révoqué : absent de la liste, refusé ; le mandat voisin, non révoqué, reste lisible.
    CouncilMandate::whereKey($this->mandateA->id)->update(['status' => CouncilMandate::REVOKED]);
    $this->getJson(rulesUrl($this->baillia))->assertOk()->assertJsonPath('past_mandates', []);
    $this->getJson(rulesUrl($this->baillia, "/mandates/{$this->mandateA->id}"))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');
    $this->getJson(rulesUrl($this->comtea, "/mandates/{$this->comteMandateA->id}"))->assertOk();
});

test('un ancien titulaire ne lit ni le registre en cours ni un jour : seul le titulaire en fonction lit un jour ancien', function () {
    rulesReport($this->artois, '2026-05-04', 404);
    // Témoin, avant la fin du mandat : le titulaire en fonction lit un jour ancien.
    foreach ([$this->baillia, $this->comtea] as $holder) {
        $this->getJson(rulesUrl($holder, '/registry/days/2026-05-04'))->assertOk()->assertJsonPath('report.treasury', 404);
    }
    $ended = rulesJump($this);

    foreach ([$this->baillia, $this->comtea, $this->baillib, $this->comteb] as $former) {
        $this->getJson(rulesUrl($former, '/registry'))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');
        foreach (['2026-05-04', rulesShift($ended['artois'], -1), $ended['artois'], '2026-05-09'] as $day) {
            $this->getJson(rulesUrl($former, '/registry/days/'.$day))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');
        }
    }
});

test('un ancien titulaire ne reçoit aucun auteur, aucun bilan remplacé, aucune version du lecteur', function () {
    $oldAuthor = mandatePlayer($this->map['cityB'], ['pseudo' => 'Ancien Scribe']);
    $ended = rulesJump($this);
    $day = rulesShift($ended['artois'], -1);
    $old = rulesReport($this->artois, $day, 111, 'Ancien libellé', ['active' => null], $oldAuthor);
    $current = rulesReport($this->artois, $day, 222, 'Libellé en place', author: $this->baillia);
    $old->update(['replaced_by_id' => $current->id]);
    rulesReport($this->artois, '2026-05-03', 333, 'Libellé en place', author: $this->comtea);
    LivestockBirth::create([
        'province_id' => $this->artois->id, 'born_on' => $day, 'character_id' => $this->baillia->id,
        'payload' => ['species' => 'pig', 'ingredient' => 'wheat', 'quantity' => 2, 'taken' => 3, 'wasted' => 0],
    ]);

    foreach ([[$this->baillia, $this->mandateA], [$this->comtea, $this->comteMandateA]] as [$former, $mandate]) {
        $show = $this->getJson(rulesUrl($former))->assertOk();
        $past = $this->getJson(rulesUrl($former, "/mandates/{$mandate->id}"))->assertOk();
        expect(collect($past->json('days'))->pluck('treasury')->all())->toBe([222, 333])
            ->and(collect($past->json('reports'))->pluck('report.treasury')->all())->toBe([222, 333])
            ->and($past->json('births'))->toHaveCount(1)
            ->and($past->getContent())->not->toContain('Ancien libellé');
        foreach ([$show, $past] as $response) {
            rulesAssertAnonymous($response, [$this->baillia, $this->comtea, $oldAuthor]);
        }
    }
});

<?php

use App\Models\CouncilMandate;
use App\Models\FinanceReport;
use App\Models\LivestockBirth;
use App\Models\ProvinceFeedPrice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;

/*
| Registre financier, lot 2 (18/12/2026, échange module-finances `45` et `46`) : lecture. Le bailli et le dirigeant en fonction lisent
| tous les jours inscrits de leur province, depuis toujours, en résumé ; le détail des comptes à partir de la veille de leur entrée en
| fonction ; un jour plus ancien, un à la fois. Les anciens titulaires relisent la période de leur mandat, rien après. Jamais un auteur,
| jamais un bilan remplacé. Montants en centimes, inventés.
*/

beforeEach(function () {
    Notification::fake();
    $this->map = mandateMap();
    $this->province = $this->map['provinceA'];
    atGameTime('2026-05-03 12:00');
    $this->bailli = mandatePlayer($this->map['cityB'], ['pseudo' => 'Intendant']);
    $this->comte = mandatePlayer($this->map['cityB'], ['pseudo' => 'Comte']);
    $this->mandate = approvedCouncil($this->bailli, $this->province, '2026-05-01', '2026-05-03', 'bailli');
    $this->comteMandate = approvedCouncil($this->comte, $this->province, '2026-05-01', '2026-05-03', 'leader');
    atGameTime('2026-05-10 12:00');
});

afterEach(fn () => Carbon::setTestNow());

function registryUrl($character, string $suffix = ''): string
{
    Passport::actingAs($character->user);

    return "/api/v1/characters/{$character->id}/finance".$suffix;
}

/** Un bilan inventé, cohérent, dont on choisit la trésorerie. */
function registryPayload(int $treasury, int $sales = 25000): array
{
    return [
        'lang' => 'fr',
        'sections' => [
            'products' => ['accounts' => [
                ['number' => '701', 'label' => 'Ventes sur le marché', 'cents' => 100000],
                ['number' => '702', 'label' => "Ventes d'animaux", 'cents' => $sales],
            ], 'total' => 100000 + $sales],
            'expenses' => ['accounts' => [['number' => '601', 'label' => 'Achats sur le marché', 'cents' => 110050]], 'total' => 110050],
            'fluctuations' => ['accounts' => [['number' => '53', 'label' => 'Caisse', 'cents' => 14950]], 'total' => 14950],
        ],
        'treasury' => $treasury,
        'livestock' => null,
        'parser' => 1,
    ];
}

function registryDay(object $test, string $day, int $treasury, array $attributes = []): FinanceReport
{
    return FinanceReport::create([
        'province_id' => $test->province->id,
        'reported_on' => $day,
        'character_id' => $test->bailli->id,
        'payload' => registryPayload($treasury),
    ] + $attributes);
}

// ─── Droits ────────────────────────────────────────────────────────────────────────────

test('le bailli et le dirigeant lisent le registre de leur province ; l\'accès le dit', function () {
    registryDay($this, '2026-05-09', 500);

    $this->getJson(registryUrl($this->bailli))->assertOk()->assertJsonPath('read.name', 'Artois')->assertJsonPath('past_mandates', []);
    $this->getJson(registryUrl($this->comte))->assertOk()->assertJsonPath('read.name', 'Artois')->assertJsonPath('can_record', false);

    foreach ([$this->bailli, $this->comte] as $reader) {
        $this->getJson(registryUrl($reader, '/registry'))->assertOk()
            ->assertJsonPath('province.name', 'Artois')->assertJsonPath('read_only', false)
            ->assertJsonPath('days.0.day', '2026-05-09')->assertJsonPath('days.0.treasury', 500);
    }
});

test('un autre conseiller, un joueur d\'une autre province et le personnage d\'un autre compte ne lisent rien', function () {
    atGameTime('2026-05-03 12:00');
    $commissaire = mandatePlayer($this->map['cityB'], ['pseudo' => 'Commissaire']);
    approvedCouncil($commissaire, $this->province, '2026-05-01', '2026-05-03', 'commissaire_mines');
    atGameTime('2026-05-10 12:00');
    $stranger = mandatePlayer($this->map['cityB'], ['pseudo' => 'Passant']);
    registryDay($this, '2026-05-09', 500);

    foreach ([$commissaire, $stranger] as $other) {
        $this->getJson(registryUrl($other))->assertOk()->assertJsonPath('read', null);
        $this->getJson(registryUrl($other, '/registry'))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');
        $this->getJson(registryUrl($other, '/registry/days/2026-05-09'))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');
    }

    Passport::actingAs($this->comte->user);
    $this->getJson("/api/v1/characters/{$this->bailli->id}/finance/registry")->assertNotFound();
});

test('sans jeton : 401', function () {
    $this->getJson("/api/v1/characters/{$this->bailli->id}/finance/registry")->assertUnauthorized();
    $this->getJson("/api/v1/characters/{$this->bailli->id}/finance/mandates/{$this->mandate->id}")->assertUnauthorized();
});

test('le dirigeant lit mais n\'inscrit toujours rien', function () {
    $this->postJson(registryUrl($this->comte, '/reports'), ['reported_on' => '2026-05-09', 'report' => registryPayload(1)])
        ->assertForbidden()->assertJsonPath('code', 'finance_not_recorder');

    expect(FinanceReport::count())->toBe(0);
});

// ─── Ce qui est servi ──────────────────────────────────────────────────────────────────

test('tous les jours depuis toujours en résumé, le détail à partir de la veille du mandat, le plus récent d\'abord', function () {
    registryDay($this, '2025-11-02', 100);
    registryDay($this, '2026-05-02', 200);
    registryDay($this, '2026-05-01', 150);
    registryDay($this, '2026-05-09', 900);

    $registry = $this->getJson(registryUrl($this->comte, '/registry'))->assertOk()
        ->assertJsonPath('detail_from', '2026-05-02')
        ->assertJsonPath('mandate.in_office_from', '2026-05-03')
        ->assertJsonPath('mandate.mid_at', '2026-06-02')
        ->assertJsonPath('mandate.end_at', '2026-07-02')
        ->assertJsonPath('mandate.ended_at', null);

    expect(collect($registry->json('days'))->pluck('day')->all())->toBe(['2026-05-09', '2026-05-02', '2026-05-01', '2025-11-02'])
        ->and($registry->json('days.0.totals'))->toBe(['products' => 125000, 'expenses' => 110050, 'fluctuations' => 14950])
        ->and(collect($registry->json('reports'))->pluck('day')->all())->toBe(['2026-05-09', '2026-05-02'])
        ->and($registry->json('reports.0.report.treasury'))->toBe(900)
        ->and($registry->json('reports.0.report'))->not->toHaveKey('parser');
});

test('jamais un auteur ni un bilan remplacé', function () {
    $old = registryDay($this, '2026-05-09', 111, ['active' => null]);
    $current = registryDay($this, '2026-05-09', 222);
    $old->update(['replaced_by_id' => $current->id]);

    $registry = $this->getJson(registryUrl($this->comte, '/registry'))->assertOk()->assertJsonCount(1, 'days')->assertJsonCount(1, 'reports');
    $day = $this->getJson(registryUrl($this->comte, '/registry/days/2026-05-09'))->assertOk()->assertJsonPath('report.treasury', 222);

    expect($registry->json('days.0.treasury'))->toBe(222);
    foreach ([$registry, $day] as $response) {
        expect($response->getContent())->not->toContain('Intendant')->not->toContain('character');
    }
});

test('un jour ancien se lit en entier, avec sa veille, ses naissances et les prix ; un jour à venir n\'a rien', function () {
    registryDay($this, '2025-11-01', 100);
    registryDay($this, '2025-11-02', 300);
    LivestockBirth::create(['province_id' => $this->province->id, 'born_on' => '2025-11-02', 'payload' => ['species' => 'pig', 'ingredient' => 'wheat', 'quantity' => 2, 'taken' => 3, 'wasted' => 0]]);
    ProvinceFeedPrice::create(['province_id' => $this->province->id, 'effective_from' => '2025-10-01', 'price_wheat' => 12]);
    ProvinceFeedPrice::create(['province_id' => $this->province->id, 'effective_from' => '2026-01-01', 'price_wheat' => 30]);

    $this->getJson(registryUrl($this->comte, '/registry/days/2025-11-02'))->assertOk()
        ->assertJsonPath('report.treasury', 300)
        ->assertJsonPath('previous.day', '2025-11-01')->assertJsonPath('previous.report.treasury', 100)
        ->assertJsonCount(1, 'births')->assertJsonCount(1, 'prices')->assertJsonPath('prices.0.effective_from', '2025-10-01');

    $this->getJson(registryUrl($this->comte, '/registry/days/2025-10-15'))->assertOk()->assertJsonPath('report', null)->assertJsonPath('previous', null);
    $this->getJson(registryUrl($this->comte, '/registry/days/2026-05-11'))->assertUnprocessable()->assertJsonPath('code', 'finance_outside_term');
    $this->getJson(registryUrl($this->comte, '/registry/days/2026-02-30'))->assertUnprocessable();
});

test('les naissances servies avec le registre partent de la veille du mandat', function () {
    foreach (['2026-04-20', '2026-05-02', '2026-05-08'] as $day) {
        LivestockBirth::create(['province_id' => $this->province->id, 'born_on' => $day, 'payload' => ['species' => 'cow', 'ingredient' => 'maize', 'quantity' => 1, 'taken' => 9, 'wasted' => 0]]);
    }

    $registry = $this->getJson(registryUrl($this->bailli, '/registry'))->assertOk();

    expect(collect($registry->json('births'))->pluck('born_on')->all())->toBe(['2026-05-08', '2026-05-02']);
});

// ─── Mandats passés ────────────────────────────────────────────────────────────────────

test('un ancien bailli et un ancien dirigeant relisent la période de leur mandat, en lecture seule, rien avant ni après', function () {
    registryDay($this, '2026-05-02', 100);
    registryDay($this, '2026-05-03', 200);
    Carbon::setTestNow($this->mandate->valid_until->copy()->addDays(60));
    $ended = $this->mandate->fresh()->holds_until->copy()->setTimezone('Europe/Paris')->toDateString();
    registryDay($this, $ended, 999);

    foreach ([[$this->bailli, $this->mandate, 'bailli'], [$this->comte, $this->comteMandate, 'leader']] as [$who, $mandate, $office]) {
        $this->getJson(registryUrl($who))->assertOk()->assertJsonPath('read', null)
            ->assertJsonPath('past_mandates.0.id', $mandate->id)->assertJsonPath('past_mandates.0.office_key', $office)
            ->assertJsonPath('past_mandates.0.in_office_from', '2026-05-03');
        $this->getJson(registryUrl($who, '/registry'))->assertForbidden();

        $past = $this->getJson(registryUrl($who, "/mandates/{$mandate->id}"))->assertOk()
            ->assertJsonPath('read_only', true)->assertJsonPath('mandate.ended_at', $ended)->assertJsonPath('detail_from', '2026-05-03');
        expect(collect($past->json('days'))->pluck('day')->all())->toBe(['2026-05-03'])
            ->and(collect($past->json('reports'))->pluck('day')->all())->toBe(['2026-05-03']);
    }
});

test('le mandat d\'un autre, ou révoqué, ou en cours : 403 sur la lecture d\'un mandat passé', function () {
    $this->getJson(registryUrl($this->bailli, "/mandates/{$this->mandate->id}"))->assertForbidden()->assertJsonPath('code', 'finance_not_reader');

    Carbon::setTestNow($this->mandate->valid_until->copy()->addDays(60));
    $this->getJson(registryUrl($this->comte, "/mandates/{$this->mandate->id}"))->assertForbidden();

    CouncilMandate::whereKey($this->mandate->id)->update(['status' => CouncilMandate::REVOKED]);
    $this->getJson(registryUrl($this->bailli))->assertOk()->assertJsonPath('past_mandates', []);
    $this->getJson(registryUrl($this->bailli, "/mandates/{$this->mandate->id}"))->assertForbidden();
});

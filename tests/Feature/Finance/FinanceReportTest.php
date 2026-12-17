<?php

use App\Console\Commands\CheckModuleData;
use App\Models\FinanceReport;
use App\Models\LivestockBirth;
use App\Models\ProvinceFeedPrice;
use App\Models\User;
use App\Services\AccountDeletion;
use App\Support\DeletionPath;
use App\Support\FinanceReportDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;

/*
| Registre financier, lot 1 (17/12/2026, échange module-finances `27` à `31`). Le bailli inscrit le bilan d'un jour de son mandat ;
| même contenu : rien n'est créé ; autre contenu : 409 puis remplacement confirmé, l'ancien gardé. Le dirigeant n'inscrit rien et ne
| reçoit pas le contexte d'un jour. Aucun auteur n'est nommé. Montants en centimes, inventés.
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
});

afterEach(fn () => Carbon::setTestNow());

function finance($character, string $suffix = ''): string
{
    Passport::actingAs($character->user);

    return "/api/v1/characters/{$character->id}/finance".$suffix;
}

/** Un bilan inventé, cohérent : 1 250,00 − 1 100,50 = 149,50. */
function financeReport(array $overrides = []): array
{
    return array_replace_recursive([
        'lang' => 'fr',
        'sections' => [
            'products' => ['accounts' => [
                ['number' => '701', 'label' => 'Ventes sur le marché', 'cents' => 100000],
                ['number' => '702', 'label' => "Ventes d'animaux", 'cents' => 25000],
            ], 'total' => 125000],
            'expenses' => ['accounts' => [
                ['number' => '601', 'label' => 'Achats sur le marché', 'cents' => 110050],
            ], 'total' => 110050],
            'fluctuations' => ['accounts' => [
                ['number' => '53', 'label' => 'Caisse', 'cents' => -35050],
                ['number' => '541234567', 'label' => 'Mandat 1234567', 'cents' => 50000],
            ], 'total' => 14950],
        ],
        'treasury' => 1234567,
        'livestock' => ['cow' => 4, 'pig' => 2],
        'parser' => 1,
    ], $overrides);
}

function financeBody(array $overrides = [], string $day = '2026-05-09'): array
{
    return ['reported_on' => $day, 'report' => financeReport($overrides)];
}

// ─── Droits ────────────────────────────────────────────────────────────────────────────

test('le bailli peut inscrire, à partir de son entrée en fonction ; le dirigeant et un inconnu non', function () {
    $this->getJson(finance($this->bailli))->assertOk()
        ->assertJsonPath('province.name', 'Artois')->assertJsonPath('can_record', true)
        ->assertJsonPath('first_day', '2026-05-03')->assertJsonPath('today', '2026-05-10');

    $this->getJson(finance($this->comte))->assertOk()->assertJsonPath('province', null)->assertJsonPath('can_record', false);
    $this->postJson(finance($this->comte, '/reports'), financeBody())->assertForbidden()->assertJsonPath('code', 'finance_not_recorder');
    $this->getJson(finance($this->comte, '/days/2026-05-09'))->assertForbidden()->assertJsonPath('code', 'finance_not_recorder');

    expect(FinanceReport::count())->toBe(0);
});

test('401 sans jeton ; 404 pour le personnage d\'un autre compte', function () {
    $this->getJson("/api/v1/characters/{$this->bailli->id}/finance")->assertUnauthorized();
    $this->postJson("/api/v1/characters/{$this->bailli->id}/finance/reports", financeBody())->assertUnauthorized();

    Passport::actingAs($this->comte->user);
    $this->getJson("/api/v1/characters/{$this->bailli->id}/finance")->assertNotFound();
    $this->postJson("/api/v1/characters/{$this->bailli->id}/finance/reports", financeBody())->assertNotFound();
});

// ─── Inscription ───────────────────────────────────────────────────────────────────────

test('un bilan s\'inscrit pour la province du poste, chiffré, sans texte collé', function () {
    $this->postJson(finance($this->bailli, '/reports'), financeBody())->assertCreated()
        ->assertJsonPath('status', 'created')->assertJsonPath('report.reported_on', '2026-05-09')->assertJsonPath('report.province', 'Artois');

    $report = FinanceReport::sole();
    expect($report->province_id)->toBe($this->province->id)
        ->and($report->character_id)->toBe($this->bailli->id)
        ->and($report->payload)->toBe(FinanceReportDocument::validate(financeReport()))
        ->and(DB::table('finance_reports')->value('payload'))->not->toContain('Caisse')
        ->and(CheckModuleData::ENCRYPTED_COLUMNS['finance_reports'])->toBe(['payload']);
});

test('les jours du mandat jusqu\'à aujourd\'hui seulement', function () {
    $url = finance($this->bailli, '/reports');

    $this->postJson($url, financeBody(day: '2026-05-03'))->assertCreated();
    $this->postJson($url, financeBody(day: '2026-05-10'))->assertCreated();
    $this->postJson($url, financeBody(day: '2026-05-02'))->assertUnprocessable()->assertJsonPath('codes.reported_on', 'finance_outside_term');
    $this->postJson($url, financeBody(day: '2026-05-11'))->assertUnprocessable()->assertJsonPath('codes.reported_on', 'finance_outside_term');

    expect(FinanceReport::count())->toBe(2);
});

test('même contenu recollé : rien n\'est créé', function () {
    $url = finance($this->bailli, '/reports');
    $this->postJson($url, financeBody())->assertCreated();

    // Lu par une autre version du lecteur, et cheptel donné dans un autre ordre : c'est le même bilan.
    $this->postJson($url, financeBody(['parser' => 2, 'livestock' => ['pig' => 2, 'cow' => 4]]))->assertOk()
        ->assertJsonPath('status', 'unchanged');

    expect(FinanceReport::count())->toBe(1);
});

test('autre contenu : 409 sans nom d\'auteur, puis remplacement confirmé ; l\'ancien reste, inactif', function () {
    $url = finance($this->bailli, '/reports');
    $this->postJson($url, financeBody())->assertCreated();
    $first = FinanceReport::sole();

    $changed = financeBody(['treasury' => 999]);
    $pending = $this->postJson($url, $changed)->assertStatus(409)
        ->assertJsonPath('code', 'finance_needs_confirmation')->assertJsonPath('existing.by_me', true);
    expect($pending->json('existing.at'))->toBe($first->created_at->toIso8601String())
        ->and($pending->getContent())->not->toContain('Intendant');
    expect(FinanceReport::count())->toBe(1);

    $this->postJson($url, $changed + ['confirm_replace' => true])->assertCreated()->assertJsonPath('status', 'replaced');

    $first->refresh();
    $active = FinanceReport::query()->where('active', true)->sole();
    expect(FinanceReport::count())->toBe(2)
        ->and($first->active)->toBeNull()
        ->and($first->replaced_by_id)->toBe($active->id)
        ->and($first->replaced_at)->not->toBeNull()
        ->and($active->payload['treasury'])->toBe(999);
});

test('une section qui ne tombe pas sur son total est refusée ; un centime d\'écart est toléré', function () {
    $url = finance($this->bailli, '/reports');

    $this->postJson($url, financeBody(['sections' => ['products' => ['total' => 125002]]]))->assertUnprocessable()
        ->assertJsonPath('codes.report', 'finance_section_mismatch');
    $this->postJson($url, financeBody(['sections' => ['products' => ['total' => 125001]]]))->assertCreated();
});

test('produits moins charges différent de la variation : simple alerte de l\'écran, l\'inscription passe', function () {
    $this->postJson(finance($this->bailli, '/reports'), financeBody([
        'sections' => ['fluctuations' => ['accounts' => [['cents' => -30000]], 'total' => 20000]],
    ]))->assertCreated();
});

test('un contenu mal formé est refusé, sans rien écrire', function (array $report) {
    $this->postJson(finance($this->bailli, '/reports'), ['reported_on' => '2026-05-09', 'report' => $report])
        ->assertUnprocessable()->assertJsonPath('codes.report', 'finance_malformed');

    expect(FinanceReport::count())->toBe(0);
})->with([
    'langue inconnue' => [financeReport(['lang' => 'de'])],
    'section en trop' => [financeReport(['sections' => ['events' => ['accounts' => [], 'total' => 0]]])],
    'montant à virgule' => [financeReport(['treasury' => 12.5])],
    'numéro de compte non numérique' => [financeReport(['sections' => ['products' => ['accounts' => [['number' => '70A']]]]])],
    'intitulé trop long' => [financeReport(['sections' => ['expenses' => ['accounts' => [['label' => str_repeat('a', 61)]]]]])],
    'espèce inconnue' => [financeReport(['livestock' => ['dragon' => 1]])],
    'trop de comptes' => [financeReport(['sections' => ['products' => [
        'accounts' => array_fill(0, 31, ['number' => '701', 'label' => 'Ventes', 'cents' => 0]), 'total' => 0,
    ]]])],
]);

// ─── Contexte d'un jour ────────────────────────────────────────────────────────────────

test('le contexte d\'un jour : inscription en place (sans nom), veille inscrite, naissances et prix du jour', function () {
    $url = finance($this->bailli, '/reports');
    $this->postJson($url, financeBody(['treasury' => 500], '2026-05-08'))->assertCreated();
    $this->postJson($url, financeBody(day: '2026-05-09'))->assertCreated();
    LivestockBirth::create(['province_id' => $this->province->id, 'born_on' => '2026-05-09', 'character_id' => $this->bailli->id,
        'payload' => ['species' => 'pig', 'ingredient' => 'wheat', 'quantity' => 2, 'taken' => 3, 'wasted' => 0]]);
    LivestockBirth::create(['province_id' => $this->province->id, 'born_on' => '2026-05-08', 'character_id' => $this->bailli->id,
        'payload' => ['species' => 'cow', 'ingredient' => 'maize', 'quantity' => 1, 'taken' => 9, 'wasted' => 0]]);
    ProvinceFeedPrice::create(['province_id' => $this->province->id, 'effective_from' => '2026-05-05', 'price_wheat' => 12]);

    $day = $this->getJson(finance($this->bailli, '/days/2026-05-09'))->assertOk()
        ->assertJsonPath('day', '2026-05-09')->assertJsonPath('recorded.by_me', true)
        ->assertJsonPath('previous.day', '2026-05-08')->assertJsonPath('previous.report.treasury', 500)
        ->assertJsonPath('previous.report.parser', null)
        ->assertJsonCount(1, 'births')->assertJsonPath('births.0.species', 'pig')
        ->assertJsonPath('prices.0.effective_from', '2026-05-05');
    expect($day->getContent())->not->toContain('Intendant');

    $this->getJson(finance($this->bailli, '/days/2026-05-07'))->assertOk()
        ->assertJsonPath('recorded', null)->assertJsonPath('previous', null)->assertJsonPath('births', []);
});

test('le contexte d\'un jour hors du mandat ou d\'une date impossible est refusé', function () {
    $this->getJson(finance($this->bailli, '/days/2026-05-02'))->assertUnprocessable();
    $this->getJson(finance($this->bailli, '/days/2026-05-11'))->assertUnprocessable();
    $this->getJson(finance($this->bailli, '/days/2026-02-30'))->assertUnprocessable();
});

test('l\'inscription d\'un autre bailli de la même province n\'est pas « par vous »', function () {
    $this->postJson(finance($this->bailli, '/reports'), financeBody())->assertCreated();
    FinanceReport::query()->update(['character_id' => null]);

    $this->getJson(finance($this->bailli, '/days/2026-05-09'))->assertOk()->assertJsonPath('recorded.by_me', false);
});

// ─── Journal d'administration ──────────────────────────────────────────────────────────

test('le journal d\'administration dit « inscrit » puis « remplacé », avec la province et l\'auteur, sans le contenu', function () {
    $admin = mandateAdmin();
    $url = finance($this->bailli, '/reports');
    $this->postJson($url, financeBody())->assertCreated();
    $this->postJson($url, financeBody(['treasury' => 999]) + ['confirm_replace' => true])->assertCreated();

    $response = $this->actingAs($admin, 'web')->get('/dashboard')->assertOk();
    $texts = $response->viewData('recentActivity')->pluck('text')->all();

    expect($texts)->toContain('Bilan financier inscrit : Artois par Intendant')
        ->and($texts)->toContain('Bilan financier remplacé : Artois par Intendant');
    $response->assertDontSee('Caisse')->assertDontSee('Mandat 1234567');
});

// ─── Vie du compte ─────────────────────────────────────────────────────────────────────

test('à la suppression du compte, le bilan reste et le lien avec son auteur est supprimé', function () {
    $this->postJson(finance($this->bailli, '/reports'), financeBody())->assertCreated();

    app(AccountDeletion::class)->deleteUser(User::find($this->bailli->user_id), DeletionPath::Api);

    $report = FinanceReport::sole();
    expect($report->character_id)->toBeNull()->and($report->payload['treasury'])->toBe(1234567);
});

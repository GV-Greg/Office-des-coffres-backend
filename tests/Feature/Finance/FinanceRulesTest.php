<?php

use App\Models\Character;
use App\Models\CouncilMandate;
use App\Models\FinanceReport;
use App\Models\LivestockBirth;
use App\Models\ProvinceFeedPrice;
use App\Models\User;
use App\Services\AccountDeletion;
use App\Services\AccountExport;
use App\Services\DashboardJournal;
use App\Support\DeletionPath;
use App\Support\FinanceReportDocument;
use App\Support\Livestock;
use App\Support\MandateCalendar;
use App\Support\PolicyChangelog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;

/*
| Registre financier, lot 1, côté serveur : les règles de Greg (17/12/2026), une à une. Qui inscrit, quels jours, quel bilan est reçu,
| ce qui se passe quand un jour est déjà inscrit, ce que le contexte d'un jour sert, la vie du compte, les textes.
| Exemples INVENTÉS : aucun collage ni nom réel. Montants en centimes.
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

/** Adresse du Registre financier d'un personnage, appelée en son nom. */
function rgUrl(Character $character, string $suffix = ''): string
{
    Passport::actingAs($character->user);

    return "/api/v1/characters/{$character->id}/finance".$suffix;
}

/**
 * Un bilan inventé, cohérent : produits 1 250,00, charges 1 100,50, variation 149,50. `$set` change des valeurs (chemin à points),
 * `$forget` en retire.
 */
function rgBilan(array $set = [], array $forget = []): array
{
    $report = [
        'lang' => 'fr',
        'sections' => [
            'products' => ['accounts' => [
                ['number' => '701', 'label' => 'Ventes de laine', 'cents' => 100000],
                ['number' => '702', 'label' => 'Ventes de fromages', 'cents' => 25000],
            ], 'total' => 125000],
            'expenses' => ['accounts' => [
                ['number' => '601', 'label' => 'Achats de grain', 'cents' => 110050],
            ], 'total' => 110050],
            'fluctuations' => ['accounts' => [
                ['number' => '53', 'label' => 'Coffre de la halle', 'cents' => -35050],
                ['number' => '541234567', 'label' => 'Lettre de change 1234567', 'cents' => 50000],
            ], 'total' => 14950],
        ],
        'treasury' => 1234567,
        'livestock' => ['cow' => 4, 'pig' => 2],
        'parser' => 1,
    ];
    foreach ($set as $path => $value) {
        Arr::set($report, $path, $value);
    }
    foreach ($forget as $path) {
        Arr::forget($report, $path);
    }

    return $report;
}

function rgBody(array $report, string $day = '2026-05-09', array $extra = []): array
{
    return ['reported_on' => $day, 'report' => $report] + $extra;
}

/** @return list<array{number: string, label: string, cents: int}> */
function rgAccounts(int $count, int $cents = 10, string $label = 'Ventes'): array
{
    return array_fill(0, $count, ['number' => '701', 'label' => $label, 'cents' => $cents]);
}

/** Un bailli en poste dans la province de Berry, entré en fonction à `$inOfficeFrom` (l'horloge est remise au 10/05 ensuite). */
function rgBailliBerry(object $test, string $inOfficeFrom, string $startedAt, string $now): Character
{
    $character = mandatePlayer($test->map['cityA'], ['pseudo' => 'Prevot']);
    atGameTime($now);
    approvedCouncil($character, $test->map['provinceB'], $startedAt, $inOfficeFrom, 'bailli');
    atGameTime('2026-05-10 12:00');

    return $character;
}

// ─── Règle 1 : qui ─────────────────────────────────────────────────────────────────────

test('seul le bailli en poste inscrit et lit le contexte d\'un jour ; le dirigeant et un joueur sans poste non', function () {
    $stranger = mandatePlayer($this->map['cityA']);

    // Témoin : le bailli lit son contexte et inscrit.
    $this->getJson(rgUrl($this->bailli))->assertOk()->assertJsonPath('can_record', true)
        ->assertJsonPath('province.name', 'Artois')->assertJsonPath('province.id', $this->province->id);
    $this->getJson(rgUrl($this->bailli, '/days/2026-05-09'))->assertOk();
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan()))->assertCreated();
    expect(FinanceReport::count())->toBe(1);

    foreach ([$this->comte, $stranger] as $other) {
        $this->getJson(rgUrl($other))->assertOk()->assertJsonPath('can_record', false)
            ->assertJsonPath('province', null)->assertJsonPath('first_day', null);
        $this->getJson(rgUrl($other, '/days/2026-05-09'))->assertForbidden()->assertJsonPath('code', 'finance_not_recorder');
        $this->postJson(rgUrl($other, '/reports'), rgBody(rgBilan(['treasury' => 5]), '2026-05-08'))
            ->assertForbidden()->assertJsonPath('code', 'finance_not_recorder');
        $this->postJson(rgUrl($other, '/reports'), rgBody(rgBilan(['treasury' => 5]), '2026-05-09', ['confirm_replace' => true]))
            ->assertForbidden()->assertJsonPath('code', 'finance_not_recorder');
    }

    expect(FinanceReport::count())->toBe(1);
});

test('un autre poste du conseil n\'inscrit pas', function (string $office) {
    $holder = mandatePlayer($this->map['cityA']);
    approvedCouncil($holder, $this->map['provinceB'], '2026-05-01', '2026-05-03', $office);

    $this->getJson(rgUrl($holder))->assertOk()->assertJsonPath('can_record', false);
    $this->postJson(rgUrl($holder, '/reports'), rgBody(rgBilan()))->assertForbidden()->assertJsonPath('code', 'finance_not_recorder');
    $this->getJson(rgUrl($holder, '/days/2026-05-09'))->assertForbidden();

    $this->getJson(rgUrl($this->bailli))->assertJsonPath('can_record', true);
    expect(FinanceReport::count())->toBe(0);
})->with(['commissaire aux mines' => ['commissaire_mines'], 'commissaire au commerce' => ['commissaire_commerce'], 'capitaine' => ['capitaine']]);

test('un mandat révoqué ou pas encore en fonction ne donne pas le droit d\'inscrire', function () {
    $elected = mandatePlayer($this->map['cityA']);
    approvedCouncil($elected, $this->map['provinceB'], '2026-05-08', null, 'bailli');

    $this->getJson(rgUrl($elected))->assertOk()->assertJsonPath('can_record', false);
    $this->postJson(rgUrl($elected, '/reports'), rgBody(rgBilan()))->assertForbidden()->assertJsonPath('code', 'finance_not_recorder');

    $this->getJson(rgUrl($this->bailli))->assertJsonPath('can_record', true);
    // Une révocation passe le statut à « revoked » et ramène la fin effective au passé.
    CouncilMandate::whereKey($this->mandate->id)->update(['status' => CouncilMandate::REVOKED, 'holds_until' => Carbon::now()->subMinute()]);
    $this->getJson(rgUrl($this->bailli))->assertOk()->assertJsonPath('can_record', false);
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan()))->assertForbidden()->assertJsonPath('code', 'finance_not_recorder');
    $this->getJson(rgUrl($this->bailli, '/days/2026-05-09'))->assertForbidden();

    expect(FinanceReport::count())->toBe(0);
});

test('sans jeton : 401 ; personnage d\'un autre compte ou inconnu : 404 ; rien n\'est écrit', function () {
    $own = "/api/v1/characters/{$this->bailli->id}/finance";
    $this->getJson($own)->assertUnauthorized();
    $this->getJson("{$own}/days/2026-05-09")->assertUnauthorized();
    $this->postJson("{$own}/reports", rgBody(rgBilan()))->assertUnauthorized();

    Passport::actingAs($this->comte->user);
    $this->getJson($own)->assertNotFound()->assertJsonPath('code', 'character_not_found');
    $this->getJson("{$own}/days/2026-05-09")->assertNotFound();
    $this->postJson("{$own}/reports", rgBody(rgBilan()))->assertNotFound();
    $this->getJson('/api/v1/characters/999999/finance')->assertNotFound();

    expect(FinanceReport::count())->toBe(0);

    // Témoin : avec son propre jeton, le même appel passe.
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan()))->assertCreated();
});

test('la province est celle du poste, jamais celle de la requête', function () {
    $berry = rgBailliBerry($this, '2026-05-03', '2026-05-01', '2026-05-03 12:00');

    $this->postJson(rgUrl($berry, '/reports'), rgBody(rgBilan(), '2026-05-09', ['province_id' => $this->province->id]))
        ->assertCreated()->assertJsonPath('report.province', 'Berry');
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(['treasury' => 77]), '2026-05-09', ['province_id' => $this->map['provinceB']->id]))
        ->assertCreated()->assertJsonPath('report.province', 'Artois');

    expect(FinanceReport::where('province_id', $this->map['provinceB']->id)->sole()->character_id)->toBe($berry->id)
        ->and(FinanceReport::where('province_id', $this->province->id)->sole()->character_id)->toBe($this->bailli->id);
});

// ─── Règle 2 : quels jours ─────────────────────────────────────────────────────────────

test('du premier jour du mandat à aujourd\'hui, la veille et le lendemain refusés, rien d\'écrit', function () {
    $url = rgUrl($this->bailli, '/reports');
    $this->getJson(rgUrl($this->bailli))->assertJsonPath('first_day', '2026-05-03')->assertJsonPath('today', '2026-05-10');

    foreach (['2026-05-02', '2026-05-11', '2025-05-05', '2026-06-30'] as $day) {
        $this->postJson($url, rgBody(rgBilan(), $day))->assertUnprocessable()->assertJsonPath('codes.reported_on', 'finance_outside_term');
        $this->getJson(rgUrl($this->bailli, "/days/{$day}"))->assertUnprocessable()->assertJsonPath('codes.reported_on', 'finance_outside_term');
    }
    expect(FinanceReport::count())->toBe(0);

    foreach (['2026-05-03', '2026-05-04', '2026-05-10'] as $day) {
        $this->postJson($url, rgBody(rgBilan(), $day))->assertCreated()->assertJsonPath('report.reported_on', $day);
        $this->getJson(rgUrl($this->bailli, "/days/{$day}"))->assertOk()->assertJsonPath('day', $day);
    }
    expect(FinanceReport::count())->toBe(3);
});

test('le premier jour est l\'entrée en fonction de ce mandat', function () {
    $berry = rgBailliBerry($this, '2026-05-06', '2026-05-04', '2026-05-06 12:00');

    $this->getJson(rgUrl($berry))->assertJsonPath('first_day', '2026-05-06');
    $this->postJson(rgUrl($berry, '/reports'), rgBody(rgBilan(), '2026-05-05'))->assertUnprocessable()->assertJsonPath('codes.reported_on', 'finance_outside_term');
    $this->getJson(rgUrl($berry, '/days/2026-05-05'))->assertUnprocessable();
    expect(FinanceReport::count())->toBe(0);

    $this->postJson(rgUrl($berry, '/reports'), rgBody(rgBilan(), '2026-05-06'))->assertCreated();
    $this->getJson(rgUrl($berry, '/days/2026-05-06'))->assertOk();
});

test('le jour du jeu commence à 04:00 : à 03:59 le lendemain n\'est pas encore là, à 04:00 il l\'est', function () {
    $url = rgUrl($this->bailli, '/reports');

    atGameTime('2026-05-11 03:59');
    $this->getJson(rgUrl($this->bailli))->assertJsonPath('today', '2026-05-10');
    $this->postJson($url, rgBody(rgBilan(), '2026-05-11'))->assertUnprocessable()->assertJsonPath('codes.reported_on', 'finance_outside_term');
    $this->getJson(rgUrl($this->bailli, '/days/2026-05-11'))->assertUnprocessable();
    $this->postJson($url, rgBody(rgBilan(), '2026-05-10'))->assertCreated();
    expect(FinanceReport::count())->toBe(1);

    atGameTime('2026-05-11 04:00');
    $this->getJson(rgUrl($this->bailli))->assertJsonPath('today', '2026-05-11');
    $this->postJson($url, rgBody(rgBilan(), '2026-05-11'))->assertCreated();
    $this->getJson(rgUrl($this->bailli, '/days/2026-05-11'))->assertOk();
    $this->postJson($url, rgBody(rgBilan(), '2026-05-12'))->assertUnprocessable();
    expect(FinanceReport::count())->toBe(2);
});

test('pendant l\'attente du successeur, 30 jours au plus après le terme : tous les jours jusqu\'à aujourd\'hui', function () {
    $termDay = MandateCalendar::gameDayOf($this->mandate->valid_until);

    // Cinq jours après le terme.
    Carbon::setTestNow($this->mandate->valid_until->copy()->addDays(5)->addHours(8));
    $today = MandateCalendar::today();
    $this->getJson(rgUrl($this->bailli))->assertOk()->assertJsonPath('can_record', true)
        ->assertJsonPath('first_day', '2026-05-03')->assertJsonPath('today', $today);
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(), $today))->assertCreated();
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(), $termDay))->assertCreated();
    $this->getJson(rgUrl($this->bailli, "/days/{$today}"))->assertOk();
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(), MandateCalendar::shiftGameDay($today, 1)))
        ->assertUnprocessable()->assertJsonPath('codes.reported_on', 'finance_outside_term');
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(), '2026-05-02'))->assertUnprocessable();

    // Une heure avant la fin de l'attente : encore bailli.
    Carbon::setTestNow($this->mandate->valid_until->copy()->addDays(30)->subHour());
    $this->getJson(rgUrl($this->bailli))->assertOk()->assertJsonPath('can_record', true);
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(), MandateCalendar::today()))->assertCreated();

    // Une heure après : plus rien, ni lecture du contexte ni inscription.
    Carbon::setTestNow($this->mandate->valid_until->copy()->addDays(30)->addHour());
    $count = FinanceReport::count();
    $this->getJson(rgUrl($this->bailli))->assertOk()->assertJsonPath('can_record', false)->assertJsonPath('province', null);
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(), MandateCalendar::today()))
        ->assertForbidden()->assertJsonPath('code', 'finance_not_recorder');
    $this->getJson(rgUrl($this->bailli, '/days/2026-05-09'))->assertForbidden();
    expect(FinanceReport::count())->toBe($count);
});

// ─── Règle 3 : le bilan reçu ───────────────────────────────────────────────────────────

test('un bilan mal formé est refusé « finance_malformed », sans rien écrire', function (array $report) {
    $url = rgUrl($this->bailli, '/reports');

    $this->postJson($url, rgBody($report))->assertUnprocessable()->assertJsonPath('codes.report', 'finance_malformed');
    expect(FinanceReport::count())->toBe(0);

    // Témoin : le bilan sain passe par la même porte, le même jour.
    $this->postJson($url, rgBody(rgBilan()))->assertCreated();
})->with([
    'langue absente' => [rgBilan([], ['lang'])],
    'langue inconnue' => [rgBilan(['lang' => 'de'])],
    'parser absent' => [rgBilan([], ['parser'])],
    'parser à zéro' => [rgBilan(['parser' => 0])],
    'parser négatif' => [rgBilan(['parser' => -1])],
    'parser en texte' => [rgBilan(['parser' => '1'])],
    'parser à virgule' => [rgBilan(['parser' => 1.5])],
    'section manquante' => [rgBilan([], ['sections.expenses'])],
    'section en trop' => [rgBilan(['sections.events' => ['accounts' => [], 'total' => 0]])],
    'comptes qui ne forment pas une liste' => [rgBilan(['sections.products.accounts' => ['a' => ['number' => '701', 'label' => 'Ventes', 'cents' => 125000]]])],
    'total absent' => [rgBilan([], ['sections.products.total'])],
    'total en texte' => [rgBilan(['sections.products.total' => '125000'])],
    'total à virgule' => [rgBilan(['sections.products.total' => 1250.5])],
    'compte sans numéro' => [rgBilan([], ['sections.products.accounts.0.number'])],
    'compte sans intitulé' => [rgBilan([], ['sections.products.accounts.0.label'])],
    'compte sans montant' => [rgBilan([], ['sections.products.accounts.0.cents'])],
    'montant à virgule' => [rgBilan(['sections.products.accounts.0.cents' => 100000.5])],
    'montant en texte' => [rgBilan(['sections.products.accounts.0.cents' => '100000'])],
    'montant au-delà de la borne' => [rgBilan(['sections.products.accounts.0.cents' => FinanceReportDocument::MAX_CENTS + 1, 'sections.products.total' => FinanceReportDocument::MAX_CENTS + 1])],
    'intitulé de 61 caractères' => [rgBilan(['sections.expenses.accounts.0.label' => str_repeat('a', 61)])],
    'intitulé de 61 caractères à accents' => [rgBilan(['sections.expenses.accounts.0.label' => str_repeat('é', 61)])],
    '31 comptes' => [rgBilan(['sections.products.accounts' => rgAccounts(31), 'sections.products.total' => 310])],
    'trésorerie à virgule' => [rgBilan(['treasury' => 12.5])],
    'trésorerie en texte' => [rgBilan(['treasury' => '1234'])],
    'trésorerie au-delà de la borne' => [rgBilan(['treasury' => FinanceReportDocument::MAX_CENTS + 1])],
    'espèce inconnue' => [rgBilan(['livestock' => ['dragon' => 1]])],
    'espèce connue et espèce inconnue' => [rgBilan(['livestock' => ['cow' => 1, 'dragon' => 1]])],
    'têtes négatives' => [rgBilan(['livestock' => ['cow' => -1]])],
    'têtes en texte' => [rgBilan(['livestock' => ['cow' => '4']])],
    'têtes à virgule' => [rgBilan(['livestock' => ['cow' => 1.5]])],
    'cheptel sans espèce nommée' => [rgBilan(['livestock' => [4, 2]])],
]);

test('un bilan dans les bornes est inscrit tel quel', function (array $report) {
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody($report))->assertCreated()->assertJsonPath('status', 'created');

    expect(FinanceReport::sole()->payload)->toBe($report);
})->with([
    'langue anglaise' => [rgBilan(['lang' => 'en'])],
    'version du lecteur élevée' => [rgBilan(['parser' => 7])],
    'trésorerie nulle (absente du collage)' => [rgBilan(['treasury' => null])],
    'trésorerie à zéro' => [rgBilan(['treasury' => 0])],
    'trésorerie négative' => [rgBilan(['treasury' => -250])],
    'trésorerie à la borne' => [rgBilan(['treasury' => FinanceReportDocument::MAX_CENTS])],
    'cheptel nul (absent du collage)' => [rgBilan(['livestock' => null])],
    'toutes les espèces connues' => [rgBilan(['livestock' => array_map(fn () => 3, Livestock::SPECIES)])],
    'une espèce à zéro tête' => [rgBilan(['livestock' => ['bees' => 0]])],
    'intitulé de 60 caractères' => [rgBilan(['sections.expenses.accounts.0.label' => str_repeat('a', 60)])],
    'intitulé de 60 caractères à accents' => [rgBilan(['sections.expenses.accounts.0.label' => str_repeat('é', 60)])],
    '30 comptes' => [rgBilan(['sections.products.accounts' => rgAccounts(30), 'sections.products.total' => 300])],
    'montant à la borne' => [rgBilan(['sections.products.accounts' => [['number' => '701', 'label' => 'Ventes', 'cents' => FinanceReportDocument::MAX_CENTS]], 'sections.products.total' => FinanceReportDocument::MAX_CENTS])],
    'section vide' => [rgBilan(['sections.expenses.accounts' => [], 'sections.expenses.total' => 0])],
]);

test('un bilan au plus gros est inscrit puis relu en entier', function () {
    $account = ['number' => str_repeat('9', 15), 'label' => str_repeat('é', 60), 'cents' => -1000];
    $section = ['accounts' => array_fill(0, 30, $account), 'total' => -30000];
    $report = rgBilan([
        'sections.products' => $section, 'sections.expenses' => $section, 'sections.fluctuations' => $section,
        'livestock' => array_map(fn () => 999999, Livestock::SPECIES),
    ]);

    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody($report))->assertCreated();

    expect(FinanceReport::sole()->payload)->toBe($report);
});

test('une section dont les comptes s\'écartent de leur total de plus d\'un centime est refusée, d\'un centime acceptée', function (string $section, int $gap, bool $accepted) {
    $report = rgBilan(["sections.{$section}.total" => rgBilan()['sections'][$section]['total'] + $gap]);

    $response = $this->postJson(rgUrl($this->bailli, '/reports'), rgBody($report));

    if ($accepted) {
        $response->assertCreated();
        expect(FinanceReport::count())->toBe(1);
    } else {
        $response->assertUnprocessable()->assertJsonPath('codes.report', 'finance_section_mismatch');
        expect(FinanceReport::count())->toBe(0);
    }
})->with(function () {
    foreach (['products', 'expenses', 'fluctuations'] as $section) {
        foreach ([2 => false, -2 => false, 5000 => false, 1 => true, -1 => true, 0 => true] as $gap => $accepted) {
            yield "{$section}, total à {$gap} centime(s)" => [$section, $gap, $accepted];
        }
    }
});

test('une section aux comptes négatifs et un total négatif tiennent la même tolérance', function () {
    $url = rgUrl($this->bailli, '/reports');

    $this->postJson($url, rgBody(rgBilan(['sections.fluctuations.total' => 14948])))->assertUnprocessable()
        ->assertJsonPath('codes.report', 'finance_section_mismatch');
    $this->postJson($url, rgBody(rgBilan([
        'sections.fluctuations' => ['accounts' => [['number' => '53', 'label' => 'Coffre', 'cents' => -500], ['number' => '54', 'label' => 'Dette', 'cents' => -300]], 'total' => -801],
    ])))->assertCreated();
    $this->postJson($url, rgBody(rgBilan([
        'sections.fluctuations' => ['accounts' => [['number' => '53', 'label' => 'Coffre', 'cents' => -500], ['number' => '54', 'label' => 'Dette', 'cents' => -300]], 'total' => -802],
    ]), '2026-05-08'))->assertUnprocessable()->assertJsonPath('codes.report', 'finance_section_mismatch');
    expect(FinanceReport::count())->toBe(1);
});

test('produits moins charges différent de la variation : le bilan est inscrit', function () {
    // 1 250,00 − 1 100,50 = 149,50 ; la variation dit 200,00 : l'écran alerte, le serveur inscrit.
    $report = rgBilan(['sections.fluctuations' => ['accounts' => [['number' => '53', 'label' => 'Coffre de la halle', 'cents' => 20000]], 'total' => 20000]]);

    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody($report))->assertCreated()->assertJsonPath('status', 'created');

    expect(FinanceReport::sole()->payload['sections']['fluctuations']['total'])->toBe(20000);
});

test('le bilan est chiffré en base, et rien du texte collé ni des inconnus n\'est gardé', function () {
    $report = rgBilan([
        'raw' => 'Derniers événements : Gontran a vendu trois vaches',
        'events' => ['Gontran a vendu trois vaches'],
        'sections.products.accounts.0.note' => 'Gontran',
    ]);

    $response = $this->postJson(rgUrl($this->bailli, '/reports'), rgBody($report));
    expect($response->status())->toBeIn([201, 422]);

    foreach (DB::table('finance_reports')->pluck('payload') as $raw) {
        expect($raw)->not->toContain('Gontran')->and($raw)->not->toContain('Derniers');
    }

    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(), '2026-05-08'))->assertCreated();
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(['treasury' => 4242]), '2026-05-08', ['confirm_replace' => true]))->assertCreated();

    $rows = DB::table('finance_reports')->orderBy('id')->get();
    expect($rows->count())->toBeGreaterThanOrEqual(2);
    foreach ($rows as $row) {
        expect($row->payload)->not->toContain('Ventes de laine')->and($row->payload)->not->toContain('Coffre de la halle')
            ->and($row->payload)->not->toContain('1234567')->and($row->payload)->not->toContain('"cents"')
            ->and(json_decode($row->payload, true))->toBeNull();
    }
    $stored = FinanceReport::whereDate('reported_on', '2026-05-08')->where('active', true)->sole()->payload;
    expect(array_keys($stored))->toBe(['lang', 'sections', 'treasury', 'livestock', 'parser'])
        ->and($stored['treasury'])->toBe(4242)
        ->and($stored['sections']['products']['accounts'][0]['label'])->toBe('Ventes de laine');
});

test('un corps sans bilan ou à date mal écrite est refusé sans rien écrire', function () {
    $url = rgUrl($this->bailli, '/reports');

    $this->postJson($url, ['reported_on' => '2026-05-09'])->assertUnprocessable();
    $this->postJson($url, ['reported_on' => '2026-05-09', 'report' => 'texte'])->assertUnprocessable();
    $this->postJson($url, ['report' => rgBilan()])->assertUnprocessable()->assertJsonPath('codes.reported_on', 'validation.required');
    foreach (['hier', '9/5/2026', '09/05/2026', '2026-5-9'] as $day) {
        $this->postJson($url, rgBody(rgBilan(), $day))->assertUnprocessable()->assertJsonPath('codes.reported_on', 'validation.date_format');
    }
    $this->getJson(rgUrl($this->bailli, '/days/2026-02-30'))->assertUnprocessable();

    expect(FinanceReport::count())->toBe(0);
});

// ─── Règle 4 : un jour déjà inscrit ────────────────────────────────────────────────────

test('même contenu : rien n\'est créé, réponse « unchanged », même relu par une autre version du lecteur', function () {
    $url = rgUrl($this->bailli, '/reports');
    $this->postJson($url, rgBody(rgBilan()))->assertCreated()->assertJsonPath('status', 'created');
    $first = FinanceReport::sole();

    atGameTime('2026-05-10 15:00');
    $this->postJson($url, rgBody(rgBilan()))->assertOk()->assertJsonPath('status', 'unchanged')->assertJsonPath('report.reported_on', '2026-05-09');
    $this->postJson($url, rgBody(rgBilan(['parser' => 9, 'livestock' => ['pig' => 2, 'cow' => 4]])))->assertOk()->assertJsonPath('status', 'unchanged');
    $this->postJson($url, rgBody(rgBilan(['parser' => 9]), '2026-05-09', ['confirm_replace' => true]))->assertOk()->assertJsonPath('status', 'unchanged');

    $rows = FinanceReport::all();
    expect($rows)->toHaveCount(1)
        ->and($rows->first()->id)->toBe($first->id)
        ->and($rows->first()->active)->toBeTrue()
        ->and($rows->first()->replaced_by_id)->toBeNull()
        ->and($rows->first()->payload['parser'])->toBe(1)
        ->and($rows->first()->created_at->toIso8601String())->toBe($first->created_at->toIso8601String());
});

test('un contenu différent, si peu que ce soit, n\'est pas « le même » : 409', function (array $changed) {
    $url = rgUrl($this->bailli, '/reports');
    $this->postJson($url, rgBody(rgBilan()))->assertCreated();

    $this->postJson($url, rgBody($changed))->assertStatus(409)->assertJsonPath('code', 'finance_needs_confirmation');

    expect(FinanceReport::count())->toBe(1)->and(FinanceReport::sole()->payload)->toBe(rgBilan());
})->with([
    'langue' => [rgBilan(['lang' => 'en'])],
    'un montant (dans la tolérance du total)' => [rgBilan(['sections.products.accounts.0.cents' => 100001])],
    'un intitulé' => [rgBilan(['sections.expenses.accounts.0.label' => 'Achats de blé'])],
    'un numéro de compte' => [rgBilan(['sections.expenses.accounts.0.number' => '602'])],
    'un total' => [rgBilan(['sections.fluctuations.total' => 14951])],
    'un compte en moins' => [rgBilan(['sections.fluctuations.accounts' => [['number' => '53', 'label' => 'Coffre de la halle', 'cents' => -35050]], 'sections.fluctuations.total' => -35050])],
    'la trésorerie' => [rgBilan(['treasury' => 999])],
    'la trésorerie absente' => [rgBilan(['treasury' => null])],
    'le cheptel' => [rgBilan(['livestock' => ['cow' => 5, 'pig' => 2]])],
    'le cheptel absent' => [rgBilan(['livestock' => null])],
]);

test('409 : la date et l\'heure de l\'inscription en place et si elle est de moi, jamais un nom', function () {
    $url = rgUrl($this->bailli, '/reports');
    $this->postJson($url, rgBody(rgBilan()))->assertCreated();
    $first = FinanceReport::sole();
    $changed = rgBody(rgBilan(['treasury' => 999]));

    atGameTime('2026-05-10 15:30');
    $mine = $this->postJson($url, $changed)->assertStatus(409)->assertJsonPath('code', 'finance_needs_confirmation')
        ->assertJsonPath('existing.by_me', true);
    expect($mine->json('existing.at'))->toBe($first->created_at->toIso8601String())
        ->and($mine->json('existing.at'))->not->toBe(Carbon::now()->toIso8601String())
        ->and(array_keys($mine->json('existing')))->toBe(['at', 'by_me'])
        ->and($mine->json('messages.fr'))->toContain('09/05/2026')->and($mine->json('messages.en'))->toContain('09/05/2026')
        ->and($mine->getContent())->not->toContain('Intendant')->and($mine->getContent())->not->toContain('Comte');

    // Inscrit par quelqu'un d'autre : « pas moi », sans dire qui.
    $first->update(['character_id' => $this->comte->id]);
    $other = $this->postJson($url, $changed)->assertStatus(409)->assertJsonPath('existing.by_me', false);
    expect($other->getContent())->not->toContain('Comte')->and($other->getContent())->not->toContain('Intendant')
        ->and($other->json('existing.at'))->toBe($first->created_at->toIso8601String());

    // Inscrit par un personnage supprimé : pas moi non plus.
    $first->update(['character_id' => null]);
    $this->postJson($url, $changed)->assertStatus(409)->assertJsonPath('existing.by_me', false);

    expect(FinanceReport::count())->toBe(1)->and(FinanceReport::sole()->active)->toBeTrue();
});

test('avec confirm_replace : une nouvelle inscription active, l\'ancienne reste, inactive, et pointe vers la nouvelle', function () {
    $url = rgUrl($this->bailli, '/reports');
    $this->postJson($url, rgBody(rgBilan()))->assertCreated();
    $first = FinanceReport::sole();
    $first->update(['character_id' => $this->comte->id]);

    atGameTime('2026-05-10 16:00');
    $this->postJson($url, rgBody(rgBilan(['treasury' => 999]), '2026-05-09', ['confirm_replace' => true]))
        ->assertCreated()->assertJsonPath('status', 'replaced')->assertJsonPath('report.reported_on', '2026-05-09');

    $first->refresh();
    $active = FinanceReport::where('active', true)->sole();
    expect(FinanceReport::count())->toBe(2)
        ->and($active->id)->not->toBe($first->id)
        ->and($active->payload['treasury'])->toBe(999)
        ->and($active->character_id)->toBe($this->bailli->id)
        ->and($active->replaced_by_id)->toBeNull()
        ->and($active->replaced_at)->toBeNull()
        ->and($first->active)->toBeNull()
        ->and($first->replaced_by_id)->toBe($active->id)
        ->and($first->replaced_at->toIso8601String())->toBe(Carbon::now()->toIso8601String())
        ->and($first->payload)->toBe(rgBilan())
        ->and($first->character_id)->toBe($this->comte->id);

    // Un bilan confirmé sur un jour libre se crée, il ne « remplace » rien.
    $this->postJson($url, rgBody(rgBilan(), '2026-05-08', ['confirm_replace' => true]))->assertCreated()->assertJsonPath('status', 'created');
    expect(FinanceReport::count())->toBe(3);
});

test('remplacements en chaîne : une seule inscription active par province et par jour', function () {
    $url = rgUrl($this->bailli, '/reports');
    foreach ([100, 200, 300] as $treasury) {
        $this->postJson($url, rgBody(rgBilan(['treasury' => $treasury]), '2026-05-09', ['confirm_replace' => true]))->assertCreated();
    }
    $this->postJson($url, rgBody(rgBilan(['treasury' => 400]), '2026-05-09'))->assertStatus(409);

    $rows = FinanceReport::orderBy('id')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows->where('active', true))->toHaveCount(1)
        ->and($rows[0]->active)->toBeNull()->and($rows[1]->active)->toBeNull()
        ->and($rows[0]->replaced_by_id)->toBe($rows[1]->id)
        ->and($rows[1]->replaced_by_id)->toBe($rows[2]->id)
        ->and($rows[2]->replaced_by_id)->toBeNull()
        ->and($rows[2]->payload['treasury'])->toBe(300);

    // La base elle-même refuse une seconde inscription active pour ce jour de cette province.
    expect(fn () => FinanceReport::create(['province_id' => $this->province->id, 'reported_on' => '2026-05-09', 'payload' => rgBilan()]))
        ->toThrow(QueryException::class);
    expect(FinanceReport::count())->toBe(3);
});

test('une autre province inscrit le même jour, le même contenu, sans rien remplacer ni se voir refuser', function () {
    $berry = rgBailliBerry($this, '2026-05-03', '2026-05-01', '2026-05-03 12:00');

    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan()))->assertCreated();
    $this->postJson(rgUrl($berry, '/reports'), rgBody(rgBilan()))->assertCreated()->assertJsonPath('status', 'created');
    $this->postJson(rgUrl($berry, '/reports'), rgBody(rgBilan(['treasury' => 1])))->assertStatus(409);

    expect(FinanceReport::where('active', true)->count())->toBe(2)
        ->and(FinanceReport::where('province_id', $this->province->id)->sole()->payload['treasury'])->toBe(1234567);
});

// ─── Règle 5 : le contexte d'un jour ───────────────────────────────────────────────────

test('la veille n\'est servie que si elle est inscrite, sans la version du lecteur, et c\'est l\'inscription active', function () {
    $url = rgUrl($this->bailli, '/reports');

    $empty = $this->getJson(rgUrl($this->bailli, '/days/2026-05-09'))->assertOk();
    expect($empty->json('previous'))->toBeNull()->and($empty->json('recorded'))->toBeNull();

    $this->postJson($url, rgBody(rgBilan(['treasury' => 500, 'parser' => 3]), '2026-05-08'))->assertCreated();
    $this->postJson($url, rgBody(rgBilan(['treasury' => 600, 'parser' => 3]), '2026-05-08', ['confirm_replace' => true]))->assertCreated();

    $served = $this->getJson(rgUrl($this->bailli, '/days/2026-05-09'))->assertOk()
        ->assertJsonPath('previous.day', '2026-05-08')->assertJsonPath('previous.report.treasury', 600);
    expect($served->json('previous.report'))->toBe(rgBilan(['treasury' => 600], ['parser']))
        ->and($served->json('previous.report'))->not->toHaveKey('parser');

    // Le jour même et le lendemain d'un jour inscrit : l'avant-veille ne compte pas.
    expect($this->getJson(rgUrl($this->bailli, '/days/2026-05-10'))->json('previous'))->toBeNull()
        ->and($this->getJson(rgUrl($this->bailli, '/days/2026-05-08'))->json('previous'))->toBeNull();
});

test('la veille d\'une autre province n\'est jamais servie, et celle du mois précédent l\'est', function () {
    $berry = rgBailliBerry($this, '2026-04-30', '2026-04-28', '2026-04-30 12:00');
    atGameTime('2026-04-30 18:00');
    $this->postJson(rgUrl($berry, '/reports'), rgBody(rgBilan(['treasury' => 31]), '2026-04-30'))->assertCreated();
    atGameTime('2026-05-10 12:00');

    // Même jour, autre province : l'Artois ne voit rien.
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(['treasury' => 7]), '2026-05-04'))->assertCreated();
    expect($this->getJson(rgUrl($this->bailli, '/days/2026-05-03'))->assertOk()->json('previous'))->toBeNull();

    // Changement de mois : la veille du 1er mai est le 30 avril.
    $this->getJson(rgUrl($berry, '/days/2026-05-01'))->assertOk()
        ->assertJsonPath('previous.day', '2026-04-30')->assertJsonPath('previous.report.treasury', 31);
    // L'inscription de l'Artois du 4 mai n'est pas celle du Berry.
    $this->getJson(rgUrl($berry, '/days/2026-05-04'))->assertOk()->assertJsonPath('recorded', null);
    $this->getJson(rgUrl($this->bailli, '/days/2026-05-04'))->assertOk()->assertJsonPath('recorded.by_me', true);
});

test('l\'inscription en place est dite par sa date et « par moi », jamais par un nom', function () {
    $url = rgUrl($this->bailli, '/reports');
    $this->postJson($url, rgBody(rgBilan(), '2026-05-08'))->assertCreated();
    $this->postJson($url, rgBody(rgBilan()))->assertCreated();
    $mine = FinanceReport::whereDate('reported_on', '2026-05-09')->sole();

    $context = $this->getJson(rgUrl($this->bailli, '/days/2026-05-09'))->assertOk()
        ->assertJsonPath('recorded.by_me', true)->assertJsonPath('recorded.at', $mine->created_at->toIso8601String());
    expect(array_keys($context->json('recorded')))->toBe(['at', 'by_me']);

    // Inscrite par un autre personnage (le comte, ou un personnage supprimé) : « pas moi », sans nom.
    FinanceReport::query()->update(['character_id' => $this->comte->id]);
    $other = $this->getJson(rgUrl($this->bailli, '/days/2026-05-09'))->assertOk()->assertJsonPath('recorded.by_me', false);
    expect($other->getContent())->not->toContain('Comte')->and($other->getContent())->not->toContain('Intendant')
        ->and($other->getContent())->not->toContain('character');

    FinanceReport::query()->update(['character_id' => null]);
    $this->getJson(rgUrl($this->bailli, '/days/2026-05-09'))->assertOk()->assertJsonPath('recorded.by_me', false);
});

test('les naissances et les prix sont ceux du jour : ni un autre jour, ni une autre province, ni une naissance retirée', function () {
    $other = $this->map['provinceB'];
    $birth = fn ($province, string $day, array $more = []) => LivestockBirth::create([
        'province_id' => $province->id, 'born_on' => $day, 'character_id' => $this->bailli->id,
        'payload' => ['species' => 'pig', 'ingredient' => 'wheat', 'quantity' => 2, 'taken' => 3, 'wasted' => 0],
    ] + $more);

    $today = [$birth($this->province, '2026-05-09'), $birth($this->province, '2026-05-09')];
    $birth($this->province, '2026-05-08');
    $birth($this->province, '2026-05-10');
    $birth($other, '2026-05-09');
    $birth($this->province, '2026-05-09', ['withdrawn_at' => Carbon::now(), 'withdrawn_by_character_id' => $this->bailli->id]);

    $price = fn ($province, string $from) => ProvinceFeedPrice::create(['province_id' => $province->id, 'effective_from' => $from, 'price_wheat' => 12]);
    $price($this->province, '2026-05-05');
    $price($this->province, '2026-05-09');
    $price($this->province, '2026-05-10');
    $price($other, '2026-05-06');

    $context = $this->getJson(rgUrl($this->bailli, '/days/2026-05-09'))->assertOk();
    expect(collect($context->json('births'))->pluck('id')->sort()->values()->all())->toBe(collect($today)->pluck('id')->sort()->values()->all())
        ->and(collect($context->json('births'))->pluck('born_on')->unique()->all())->toBe(['2026-05-09'])
        ->and(collect($context->json('prices'))->pluck('effective_from')->all())->toBe(['2026-05-09', '2026-05-05'])
        ->and(collect($context->json('prices'))->pluck('editable')->unique()->all())->toBe([false]);

    // Le lendemain : sa naissance et son prix entrent, ceux de la veille restent des prix en vigueur mais plus des naissances.
    $next = $this->getJson(rgUrl($this->bailli, '/days/2026-05-10'))->assertOk();
    expect($next->json('births'))->toHaveCount(1)->and($next->json('births.0.born_on'))->toBe('2026-05-10')
        ->and(collect($next->json('prices'))->pluck('effective_from')->all())->toBe(['2026-05-10', '2026-05-09', '2026-05-05']);

    // Un jour sans naissance ni prix.
    $this->getJson(rgUrl($this->bailli, '/days/2026-05-04'))->assertOk()->assertJsonPath('births', []);
});

// ─── Règle 6 : vie du compte ───────────────────────────────────────────────────────────

test('à la suppression du compte, tous les bilans restent, seul le lien avec l\'auteur est coupé', function () {
    $url = rgUrl($this->bailli, '/reports');
    $this->postJson($url, rgBody(rgBilan(['treasury' => 100])))->assertCreated();
    $this->postJson($url, rgBody(rgBilan(['treasury' => 200]), '2026-05-09', ['confirm_replace' => true]))->assertCreated();
    $this->postJson($url, rgBody(rgBilan(['treasury' => 300]), '2026-05-08'))->assertCreated();
    $kept = FinanceReport::create(['province_id' => $this->province->id, 'reported_on' => '2026-05-07', 'character_id' => $this->comte->id, 'payload' => rgBilan(['treasury' => 5])]);
    expect(FinanceReport::whereNotNull('character_id')->count())->toBe(4);

    app(AccountDeletion::class)->deleteUser(User::find($this->bailli->user_id), DeletionPath::Api);

    expect(Character::find($this->bailli->id))->toBeNull()
        ->and(FinanceReport::count())->toBe(4)
        ->and(FinanceReport::whereNull('character_id')->count())->toBe(3)
        ->and($kept->fresh()->character_id)->toBe($this->comte->id);
    $chain = FinanceReport::whereDate('reported_on', '2026-05-09')->orderBy('id')->get();
    expect($chain)->toHaveCount(2)
        ->and($chain[0]->payload['treasury'])->toBe(100)->and($chain[0]->replaced_by_id)->toBe($chain[1]->id)
        ->and($chain[1]->payload['treasury'])->toBe(200)->and($chain[1]->active)->toBeTrue();

    // Le journal d'administration ne perd pas non plus ces lignes.
    $texts = app(DashboardJournal::class)->read()['events']->pluck('text')->all();
    expect(collect($texts)->filter(fn ($text) => str_starts_with($text, 'Bilan financier'))->count())->toBe(4);

    // Et le successeur lit encore ce qu'a inscrit son prédécesseur.
    $successor = mandatePlayer($this->map['cityA'], ['pseudo' => 'Bailli suivant']);
    approvedCouncil($successor, $this->province, '2026-05-01', '2026-05-03', 'bailli');
    $this->getJson(rgUrl($successor, '/days/2026-05-09'))->assertOk()
        ->assertJsonPath('recorded.by_me', false)->assertJsonPath('previous.report.treasury', 300);
});

test('l\'export des données du compte ne contient aucun bilan et le dit', function () {
    $report = rgBilan(['sections.products.accounts.0.label' => 'Tonte des brebis de Saint-Omer']);
    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody($report))->assertCreated();

    $built = app(AccountExport::class)->build($this->bailli->user->fresh());
    $json = json_encode($built, JSON_UNESCAPED_UNICODE);
    expect($json)->toContain('Intendant')
        ->and($json)->not->toContain('Tonte des brebis')->and($json)->not->toContain('Ventes de fromages')
        ->and($json)->not->toContain('1234567')->and($json)->not->toContain('finance_reports')
        ->and(collect(array_keys($built))->filter(fn ($key) => str_contains((string) $key, 'finance'))->all())->toBe([]);

    Passport::actingAs($this->bailli->user);
    $api = $this->getJson('/api/v1/auth/account/export')->assertOk();
    expect($api->getContent())->not->toContain('Tonte des brebis')->and($api->getContent())->not->toContain('Ventes de fromages');
});

// ─── Règle 7 : les textes ──────────────────────────────────────────────────────────────

test('la phrase de l\'export du compte, validée au mot près, cite les bilans du Registre financier', function () {
    $fr = "Les réglages, les réserves et l'inventaire de la ville ou de la province que vous gérez (maire, commissaire au commerce), ainsi que les naissances et les prix de la nourriture du Livre des naissances et les bilans du Registre financier, sont rattachés au poste et transmis à votre successeur : ils n'apparaissent pas ici.";
    $en = 'The settings, reserves and inventory of the city or province you manage (mayor, Trade Minister), and the births and food prices of the Birth Register and the reports of the Financial Register, are linked to the office and handed on to your successor: they do not appear here.';

    expect(trans('export.not_included.shared_data', [], 'fr'))->toBe($fr)
        ->and(trans('export.not_included.shared_data', [], 'en'))->toBe($en)
        ->and(app(AccountExport::class)->build($this->bailli->user->fresh())['not_included']['shared_data'])->toBe("{$fr} / {$en}");
});

test('les messages de refus existent en français et en anglais, avec les mêmes clés, et sortent dans les deux langues', function () {
    $fr = trans('finance.api', [], 'fr');
    $en = trans('finance.api', [], 'en');

    expect(array_keys($fr))->toBe(['finance_not_recorder', 'finance_not_reader', 'finance_outside_term', 'finance_malformed', 'finance_section_mismatch', 'finance_needs_confirmation'])
        ->and(array_keys($en))->toBe(array_keys($fr));
    foreach ($fr as $key => $text) {
        expect($text)->toBeString()->not->toBe('')->and($en[$key])->toBeString()->not->toBe('')->and($en[$key])->not->toBe($text)
            ->and(preg_match_all('/:\w+/', $text, $a))->toBe(preg_match_all('/:\w+/', $en[$key], $b))
            ->and($a[0])->toBe($b[0]);
    }

    $stranger = mandatePlayer($this->map['cityA']);
    $refusal = $this->postJson(rgUrl($stranger, '/reports'), rgBody(rgBilan()))->assertForbidden();
    expect($refusal->json('messages.fr'))->toBe($fr['finance_not_recorder'])->and($refusal->json('messages.en'))->toBe($en['finance_not_recorder']);

    $outside = $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(), '2026-05-02'))->assertUnprocessable();
    expect($outside->json('messages.reported_on.fr'))->toBe($fr['finance_outside_term'])
        ->and($outside->json('messages.reported_on.en'))->toBe($en['finance_outside_term']);

    $malformed = $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(['lang' => 'de'])))->assertUnprocessable();
    expect($malformed->json('messages.report.fr'))->toBe($fr['finance_malformed'])->and($malformed->json('messages.report.en'))->toBe($en['finance_malformed']);

    $mismatch = $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(['sections.products.total' => 1])))->assertUnprocessable();
    expect($mismatch->json('messages.report.fr'))->toBe($fr['finance_section_mismatch'])->and($mismatch->json('messages.report.en'))->toBe($en['finance_section_mismatch']);

    $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan()))->assertCreated();
    $pending = $this->postJson(rgUrl($this->bailli, '/reports'), rgBody(rgBilan(['treasury' => 1])))->assertStatus(409);
    expect($pending->json('messages.fr'))->toBe(str_replace(':date', '09/05/2026', $fr['finance_needs_confirmation']))
        ->and($pending->json('messages.en'))->toBe(str_replace(':date', '09/05/2026', $en['finance_needs_confirmation']))
        ->and($pending->json('messages.fr'))->not->toContain(':date');
});

test('l\'entrée du journal de la politique est substantielle, décidée par Greg, datée du 17/12/2026', function () {
    $entry = (new PolicyChangelog)->find('2026-12-17-registre-financier');

    expect($entry)->not->toBeNull()
        ->and($entry['substantial'])->toBeTrue()
        ->and($entry['decided_by'])->toBe('Greg')
        ->and($entry['date'])->toBe('2026-12-17')
        ->and($entry['summary']['fr'])->toBeString()->toContain('Registre financier')
        ->and($entry['summary']['en'])->toBeString()->toContain('Financial Register')
        ->and($entry['summary']['en'])->not->toBe($entry['summary']['fr'])
        ->and(PolicyChangelog::problems($entry))->toBe([]);
});

test('le journal d\'administration dit « inscrit » puis « remplacé », avec la province et l\'auteur, sans le contenu ni les doublons', function () {
    $url = rgUrl($this->bailli, '/reports');
    $lines = fn () => collect(app(DashboardJournal::class)->read()['events'])
        ->filter(fn ($event) => str_starts_with($event['text'], 'Bilan financier'))->values();

    expect($lines())->toHaveCount(0);

    $this->postJson($url, rgBody(rgBilan()))->assertCreated();
    expect($lines()->pluck('text')->all())->toBe(['Bilan financier inscrit : Artois par Intendant']);

    // Ni le « même contenu » ni le refus de remplacer n'écrivent au journal.
    $this->postJson($url, rgBody(rgBilan(['parser' => 2])))->assertOk();
    $this->postJson($url, rgBody(rgBilan(['treasury' => 999])))->assertStatus(409);
    expect($lines())->toHaveCount(1);

    $this->postJson($url, rgBody(rgBilan(['treasury' => 999]), '2026-05-09', ['confirm_replace' => true]))->assertCreated();
    $texts = $lines()->pluck('text')->all();
    expect($texts)->toHaveCount(2)
        ->and(array_count_values($texts))->toBe(['Bilan financier inscrit : Artois par Intendant' => 1, 'Bilan financier remplacé : Artois par Intendant' => 1]);

    $line = $lines()->first();
    expect($line['domain'])->toBe(DashboardJournal::ECONOMY)
        ->and(app(DashboardJournal::class)->read(DashboardJournal::SECURITY)['events']->filter(fn ($event) => str_starts_with($event['text'], 'Bilan financier'))->count())->toBe(0)
        ->and(app(DashboardJournal::class)->read(DashboardJournal::ECONOMY)['events']->filter(fn ($event) => str_starts_with($event['text'], 'Bilan financier'))->count())->toBe(2)
        ->and(json_encode($lines()->all()))->not->toContain('Ventes de laine')->and(json_encode($lines()->all()))->not->toContain('1234567');

    // Une autre province, un autre auteur.
    $berry = rgBailliBerry($this, '2026-05-03', '2026-05-01', '2026-05-03 12:00');
    $this->postJson(rgUrl($berry, '/reports'), rgBody(rgBilan()))->assertCreated();
    expect($lines()->pluck('text')->all())->toContain('Bilan financier inscrit : Berry par Prevot');
});

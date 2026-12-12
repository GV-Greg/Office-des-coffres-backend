<?php

use App\Models\MineReport;
use App\Models\User;
use App\Services\MineRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;

/*
| Registre des mines — écriture (PR 1b). Trois cas imposés par le fil : identique → refus,
| tronqué → refus, un jour de plus ou une valeur corrigée → accepté et remplacement visible.
*/

beforeEach(function () {
    Notification::fake();
    $this->map = mandateMap();
    atGameTime('2026-05-10 12:00');
    // Réside en Berry, commissaire aux mines en Artois : la province écrite est celle du POSTE.
    $this->commissaire = mandatePlayer($this->map['cityB']);
    approvedCouncil($this->commissaire, $this->map['provinceA'], '2026-05-01', '2026-05-03', 'commissaire_mines');
    Passport::actingAs($this->commissaire->user);
});

afterEach(fn () => Carbon::setTestNow());

function mineDay(array $days, array $states = []): array
{
    return ['mines' => [['number' => 1, 'noeud' => '236', 'label' => "Mine d'or", 'resource' => 'OR', 'days' => $days]], 'states' => $states];
}

function postReport($test, $character, array $report, array $extra = [])
{
    return $test->postJson("/api/v1/characters/{$character->id}/mine-reports", $extra + [
        'raw' => "Mine 1 : Mine d'or - Noeud 236\n…",
        'report' => $report,
        'prices' => ['OR' => 1, 'PIERRE' => 20],
        'rate' => 0.7,
    ]);
}

$twoDays = ['2026-05-08' => ['heures' => 53, 'production' => 139.97], '2026-05-09' => ['heures' => 58, 'production' => 272.39]];

test('un commissaire aux mines enregistre un relevé dans la province de son POSTE, daté du DERNIER JOUR de ses données, estampillé', function () use ($twoDays) {
    postReport($this, $this->commissaire, mineDay($twoDays))
        ->assertCreated()
        ->assertJsonPath('report.province_id', $this->map['provinceA']->id)
        ->assertJsonPath('report.reported_at', '2026-05-09')
        ->assertJsonPath('report.office_key', 'commissaire_mines')
        ->assertJsonPath('replaced', null);

    $report = MineReport::sole();
    expect($report->character_id)->toBe($this->commissaire->id)
        ->and($report->active)->toBeTrue()
        ->and($report->payload['raw'])->toStartWith("Mine 1 : Mine d'or")
        ->and($report->payload['rate'])->toBe(0.7);
});

test('un collage de la longueur maximale (200 000 caractères) est enregistré et relu à l\'identique ; un caractère de plus est refusé', function () use ($twoDays) {
    // Chiffré, il pèse bien plus que 65 535 octets : la colonne est un MEDIUMTEXT (EncryptedColumnCapacityTest).
    $raw = str_repeat('é', 200000);

    postReport($this, $this->commissaire, mineDay($twoDays), ['raw' => $raw])->assertCreated();
    expect(MineReport::sole()->payload['raw'])->toBe($raw);

    postReport($this, $this->commissaire, mineDay($twoDays), ['raw' => $raw.'é'])->assertUnprocessable()->assertJsonValidationErrors('raw');
});

test('le bailli écrit aussi, estampillé bailli', function () use ($twoDays) {
    $bailli = mandatePlayer($this->map['cityA']);
    approvedCouncil($bailli, $this->map['provinceA'], '2026-05-01', '2026-05-03', 'bailli');
    Passport::actingAs($bailli->user);

    postReport($this, $bailli, mineDay($twoDays))->assertCreated()->assertJsonPath('report.office_key', 'bailli');
});

test('le dirigeant consulte mais n\'écrit pas ; un autre poste non plus — refus bilingue', function () use ($twoDays) {
    foreach (['leader', 'juge'] as $office) {
        $other = mandatePlayer($this->map['cityA']);
        approvedCouncil($other, $this->map['provinceA'], '2026-05-01', '2026-05-03', $office);
        Passport::actingAs($other->user);

        postReport($this, $other, mineDay($twoDays))
            ->assertUnprocessable()
            ->assertJsonPath('codes.character', 'mine_not_authorized')
            ->assertJsonStructure(['messages' => ['character' => ['fr', 'en']]]);
    }
    expect(MineReport::count())->toBe(0);
});

test('le personnage d\'un autre compte : 404, rien n\'est écrit', function () use ($twoDays) {
    Passport::actingAs(User::factory()->create());

    postReport($this, $this->commissaire, mineDay($twoDays))->assertNotFound();
    expect(MineReport::count())->toBe(0);
});

test('R3 bis — un relevé IDENTIQUE est refusé, même si le texte collé diffère', function () use ($twoDays) {
    postReport($this, $this->commissaire, mineDay($twoDays))->assertCreated();

    // Même relevé analysé, autre texte collé et nombres écrits autrement (58 / 58.0) : identique.
    $same = $twoDays;
    $same['2026-05-09']['heures'] = 58.0;
    postReport($this, $this->commissaire, mineDay($same), ['raw' => "  Mine 1 : Mine d'or - Noeud 236\n\n…", 'confirm_replace' => true])
        ->assertUnprocessable()
        ->assertJsonPath('codes.report', 'mine_report_identical');

    expect(MineReport::count())->toBe(1)->and(MineReport::sole()->active)->toBeTrue();
});

test('R3 bis — un relevé qui en dit STRICTEMENT MOINS est refusé', function () use ($twoDays) {
    postReport($this, $this->commissaire, mineDay($twoDays))->assertCreated();

    postReport($this, $this->commissaire, mineDay(['2026-05-09' => $twoDays['2026-05-09']]), ['confirm_replace' => true])
        ->assertUnprocessable()
        ->assertJsonPath('codes.report', 'mine_report_less');

    expect(MineReport::count())->toBe(1);
});

test('R3 — un jour de plus demande une confirmation, qui nomme l\'auteur à remplacer ; rien n\'est écrit sans elle', function () use ($twoDays) {
    postReport($this, $this->commissaire, mineDay($twoDays))->assertCreated();
    // Même dernier jour (09/05) avec un jour plus ancien en plus : même date, donc remplacement à confirmer.
    $more = $twoDays + ['2026-05-07' => ['heures' => 40]];

    postReport($this, $this->commissaire, mineDay($more))
        ->assertStatus(409)
        ->assertJsonPath('code', 'mine_report_needs_confirmation')
        ->assertJsonPath('existing.pseudo', $this->commissaire->pseudo)
        ->assertJsonPath('existing.office_key', 'commissaire_mines')
        ->assertJsonStructure(['messages' => ['fr', 'en']]);

    expect(MineReport::count())->toBe(1);
});

test('R3 bis — un autre titulaire remplace avec un jour de plus : l\'ancien reste, remplacé et visible', function () use ($twoDays) {
    postReport($this, $this->commissaire, mineDay($twoDays))->assertCreated();
    $old = MineReport::sole();

    $bailli = mandatePlayer($this->map['cityA']);
    approvedCouncil($bailli, $this->map['provinceA'], '2026-05-01', '2026-05-03', 'bailli');
    Passport::actingAs($bailli->user);
    $more = $twoDays + ['2026-05-07' => ['heures' => 40]];

    postReport($this, $bailli, mineDay($more), ['confirm_replace' => true])
        ->assertCreated()
        ->assertJsonPath('replaced.pseudo', $this->commissaire->pseudo);

    $old->refresh();
    $new = MineReport::where('active', true)->sole();
    expect(MineReport::count())->toBe(2)
        ->and($old->active)->toBeNull()
        ->and($old->replaced_by_id)->toBe($new->id)
        ->and($old->replaced_at)->not->toBeNull()
        ->and($new->office_key)->toBe('bailli');
});

test('R3 bis — une valeur CORRIGÉE, même nombre de faits, est acceptée', function () use ($twoDays) {
    postReport($this, $this->commissaire, mineDay($twoDays))->assertCreated();
    $fixed = $twoDays;
    $fixed['2026-05-09']['production'] = 280;

    postReport($this, $this->commissaire, mineDay($fixed), ['confirm_replace' => true])->assertCreated();
    expect(MineReport::count())->toBe(2)->and(MineReport::where('active', true)->count())->toBe(1);
});

test('R3 bis — un relevé PLUS COURT qui corrige une valeur est accepté', function () use ($twoDays) {
    postReport($this, $this->commissaire, mineDay($twoDays))->assertCreated();

    postReport($this, $this->commissaire, mineDay(['2026-05-09' => ['heures' => 60]]), ['confirm_replace' => true])->assertCreated();

    expect(MineReport::count())->toBe(2)
        ->and(MineReport::where('active', true)->sole()->payload['report']['mines'][0]['days'])->toBe(['2026-05-09' => ['heures' => 60]]);
});

test('la comparaison ignore le libellé de langue et l\'ordre des mines, et claveté sur le nœud', function () {
    $fr = ['mines' => [
        ['number' => 1, 'noeud' => '236', 'label' => "Mine d'or", 'days' => ['2026-05-09' => ['heures' => 5]]],
        ['number' => 2, 'noeud' => '228', 'label' => 'Mine de fer', 'days' => ['2026-05-09' => ['heures' => 7]]],
    ]];
    $en = ['mines' => [
        ['number' => 2, 'noeud' => '228', 'label' => 'Iron mine', 'days' => ['2026-05-09' => ['heures' => '7']]],
        ['number' => 1, 'noeud' => '236', 'label' => 'Gold mine', 'days' => ['2026-05-09' => ['heures' => 5.0]]],
    ]];

    expect(MineRegistry::facts($en))->toBe(MineRegistry::facts($fr));
});

// Greg, 10/10/2026 : un collage porte les 7 derniers jours du jeu ; sa date est le DERNIER jour de ses
// données. Un ancien collage rattrape un jour manquant sans remplacer le relevé du jour.
test('un ancien collage se date de ses données : il rattrape un jour, sans remplacer le relevé du jour', function () use ($twoDays) {
    postReport($this, $this->commissaire, mineDay($twoDays))->assertCreated()->assertJsonPath('report.reported_at', '2026-05-09');

    $old = ['2026-05-01' => ['heures' => 30, 'production' => 90], '2026-05-02' => ['heures' => 31]];
    postReport($this, $this->commissaire, mineDay($old))
        ->assertCreated()
        ->assertJsonPath('report.reported_at', '2026-05-02')
        ->assertJsonPath('replaced', null);

    expect(MineReport::where('active', true)->count())->toBe(2);
});

test('un relevé daté dans le futur est refusé ; sans aucune date, il prend le jour de Paris', function () {
    postReport($this, $this->commissaire, mineDay(['2026-05-12' => ['heures' => 3]]))
        ->assertUnprocessable()
        ->assertJsonPath('codes.report', 'mine_report_future');

    postReport($this, $this->commissaire, mineDay([]))->assertCreated()->assertJsonPath('report.reported_at', '2026-05-10');
});

test('la forme est validée : pas de mines, pas de texte collé → 422 bilingue', function () {
    $this->postJson("/api/v1/characters/{$this->commissaire->id}/mine-reports", ['report' => ['mines' => []]])
        ->assertUnprocessable()
        ->assertJsonStructure(['codes' => ['raw', 'report.mines'], 'messages' => ['raw' => ['fr', 'en']]]);
});

// ─── Accès : ce que l'écran affiche AVANT l'envoi (brief §2) ───────────────────────────────

test('l\'accès dit la province du POSTE pour écrire et lire ; le dirigeant lit seulement ; un joueur sans poste, rien', function () {
    $this->getJson("/api/v1/characters/{$this->commissaire->id}/mine-registry")
        ->assertOk()
        ->assertJsonPath('write.id', $this->map['provinceA']->id)
        ->assertJsonPath('write.name', 'Artois')
        ->assertJsonPath('read.name', 'Artois');

    $leader = mandatePlayer($this->map['cityA']);
    approvedCouncil($leader, $this->map['provinceA'], '2026-05-01', '2026-05-03', 'leader');
    Passport::actingAs($leader->user);
    $this->getJson("/api/v1/characters/{$leader->id}/mine-registry")
        ->assertOk()->assertJsonPath('write', null)->assertJsonPath('read.name', 'Artois');

    $nobody = mandatePlayer($this->map['cityA']);
    Passport::actingAs($nobody->user);
    $this->getJson("/api/v1/characters/{$nobody->id}/mine-registry")
        ->assertOk()->assertJsonPath('write', null)->assertJsonPath('read', null);
});

test('l\'accès d\'un personnage d\'un autre compte : 404', function () {
    Passport::actingAs(User::factory()->create());
    $this->getJson("/api/v1/characters/{$this->commissaire->id}/mine-registry")->assertNotFound();
});

test('l\'auteur remplacé porte le libellé de son poste en FR et EN (l\'écran le nomme)', function () use ($twoDays) {
    postReport($this, $this->commissaire, mineDay($twoDays))->assertCreated()->assertJsonPath('report.province_name', 'Artois');

    postReport($this, $this->commissaire, mineDay($twoDays + ['2026-05-07' => ['heures' => 1]]))
        ->assertStatus(409)
        ->assertJsonPath('existing.office_label.fr', 'Commissaire aux mines')
        ->assertJsonPath('existing.office_label.en', 'Mines Superintendent');
});

test('le relevé analysé garde le libellé et la ressource de chaque mine (lectures, PR 4)', function () use ($twoDays) {
    postReport($this, $this->commissaire, mineDay($twoDays))->assertCreated();

    expect(MineReport::sole()->payload['report']['mines'][0])
        ->toMatchArray(['number' => 1, 'noeud' => '236', 'label' => "Mine d'or", 'resource' => 'OR']);
});

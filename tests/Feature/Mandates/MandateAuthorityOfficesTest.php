<?php

use App\Models\Character;
use App\Services\CustomsOfficers;
use App\Services\MandateAuthority;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

/*
| Autorité des mandats — qui peut quoi, poste par poste (tests de mutation, 06/12/2026).
|
| MandateAuthority est le seul point d'entrée des modules : une liste de postes qui perd ou gagne un titre, c'est un droit
| qui disparaît ou qui s'ouvre sans que personne le décide. Ces tests posent chaque poste sur un personnage et lisent ce
| qu'il peut faire ; ils tiennent aussi les chemins que les autres suites ne traversaient pas (niveau 2 de la validation des
| douaniers, rôle de sécurité d'un maire ou d'un douanier sans poste, chargement des relations).
*/

beforeEach(function () {
    Notification::fake();
    $this->map = mandateMap();
    $this->authority = app(MandateAuthority::class);
    atGameTime('2026-05-10 12:00');

    /** Un conseiller en fonction, poste posé : mandat élu le 01/05, en fonction le 03/05. */
    $this->seat = function (?string $office, $province = null, $city = null): Character {
        $character = mandatePlayer($city ?? $this->map['cityA']);
        approvedCouncil($character, $province ?? $this->map['provinceA'], '2026-05-01', '2026-05-03', $office);

        return $character;
    };
});

afterEach(fn () => Carbon::setTestNow());

// ─── La matrice des droits, poste par poste ────────────────────────────────────────────────

test('chaque poste ouvre exactement les droits que la politique lui donne, ni plus ni moins', function (?string $office, array $expected) {
    $character = ($this->seat)($office);
    $a = $this->authority;

    $granted = array_keys(array_filter([
        'écrire les mines' => $a->canManageMines($character) !== null,
        'lire les mines' => $a->canReadMines($character) !== null,
        'écrire les prix' => $a->canManagePrices($character) !== null,
        'lire les prix' => $a->canReadPrices($character) !== null,
        'inscrire les naissances' => $a->birthWriterMandate($character) !== null,
        'lire le livre des naissances' => $a->livestockReaderMandate($character) !== null,
        'écrire les prix de la nourriture' => $a->canManageFeedPrices($character) !== null,
        'écrire l\'inventaire de la province' => $a->canManageProvinceInventory($character) !== null,
        'lire l\'inventaire de la province' => $a->canReadProvinceInventory($character) !== null,
    ]));

    expect($granted)->toBe($expected);
})->with([
    'commissaire aux mines' => ['commissaire_mines', ['écrire les mines', 'lire les mines', 'écrire les prix', 'lire les prix']],
    'bailli' => ['bailli', ['écrire les mines', 'lire les mines', 'écrire les prix', 'lire les prix', 'inscrire les naissances',
        'lire le livre des naissances', 'écrire les prix de la nourriture']],
    'commissaire au commerce' => ['commissaire_commerce', ['lire les mines', 'écrire les prix', 'lire les prix',
        'écrire l\'inventaire de la province', 'lire l\'inventaire de la province']],
    'dirigeant' => ['leader', ['lire les mines', 'lire les prix', 'lire le livre des naissances', 'lire l\'inventaire de la province']],
    'juge : aucun de ces droits' => ['juge', []],
    'conseiller sans poste' => [null, []],
]);

test('le rôle de sécurité d\'un poste du conseil : les six postes du Registre de douane sont reconnus, les autres non', function (string $office, ?string $expected) {
    $scope = $this->authority->securityScope(($this->seat)($office));

    expect($scope['office'] ?? null)->toBe($expected)
        ->and($scope === null ? null : $scope['province']->id)->toBe($expected === null ? null : $this->map['provinceA']->id);
})->with([
    'prévôt des maréchaux' => ['prevot_des_marechaux', 'prevot_des_marechaux'],
    'connétable' => ['connetable', 'connetable'],
    'capitaine' => ['capitaine', 'capitaine'],
    'juge' => ['juge', 'juge'],
    'procureur' => ['procureur', 'procureur'],
    'dirigeant' => ['leader', 'leader'],
    'bailli : aucun rôle de sécurité' => ['bailli', null],
    'commissaire aux mines : aucun rôle de sécurité' => ['commissaire_mines', null],
]);

test('le trio de sécurité est le prévôt, le connétable et le capitaine, et eux seuls', function (string $office, bool $inTrio) {
    ($this->seat)($office);

    expect($this->authority->provinceHasSecurityTrio($this->map['provinceA']))->toBe($inTrio)
        ->and($this->authority->provinceHasSecurityTrio($this->map['provinceB']))->toBeFalse();
})->with([
    'prévôt' => ['prevot_des_marechaux', true],
    'connétable' => ['connetable', true],
    'capitaine' => ['capitaine', true],
    'juge' => ['juge', false],
    'procureur' => ['procureur', false],
    'dirigeant' => ['leader', false],
]);

// ─── Validation des douaniers : le niveau 2 ────────────────────────────────────────────────

test('sans prévôt ni connétable connu, le capitaine et le dirigeant valident au niveau 2, dans la province de leur poste', function (string $office) {
    $character = ($this->seat)($office);
    $scope = $this->authority->customsDeciderScope($character);

    expect($this->authority->customsDeciderLevel($character, $this->map['provinceA']))->toBe(2)
        ->and($this->authority->customsDeciderLevel($character, $this->map['provinceB']))->toBeNull()
        ->and($scope['level'])->toBe(2)
        ->and($scope['province']->id)->toBe($this->map['provinceA']->id);
})->with(['capitaine', 'leader']);

test('sans prévôt ni connétable connu, le maire d\'une ville de la province valide au niveau 2', function () {
    $mayor = mandatePlayer($this->map['cityB']);
    approvedMayor($mayor, $this->map['cityA'], '2026-05-01');
    $scope = $this->authority->customsDeciderScope($mayor);

    expect($this->authority->customsDeciderLevel($mayor, $this->map['provinceA']))->toBe(2)
        ->and($this->authority->customsDeciderLevel($mayor, $this->map['provinceB']))->toBeNull()
        ->and($scope['level'])->toBe(2)
        ->and($scope['province']->id)->toBe($this->map['provinceA']->id);
});

test('un prévôt ou un connétable connu éteint le niveau 2 : le capitaine, le dirigeant et le maire ne valident plus', function (string $primary) {
    ($this->seat)($primary);
    $captain = ($this->seat)('capitaine');
    $leader = ($this->seat)('leader');
    $mayor = mandatePlayer($this->map['cityA2']);
    approvedMayor($mayor, $this->map['cityA2'], '2026-05-01');

    foreach ([$captain, $leader, $mayor] as $character) {
        expect($this->authority->customsDeciderLevel($character, $this->map['provinceA']))->toBeNull()
            ->and($this->authority->customsDeciderScope($character))->toBeNull();
    }
})->with(['prevot_des_marechaux', 'connetable']);

test('le prévôt et le connétable valident toujours au niveau 1, même quand les autres sont éteints', function (string $primary) {
    $character = ($this->seat)($primary);

    expect($this->authority->customsDeciderLevel($character, $this->map['provinceA']))->toBe(1)
        ->and($this->authority->customsDeciderScope($character)['level'])->toBe(1);
})->with(['prevot_des_marechaux', 'connetable']);

test('un personnage sans aucun poste ni mairie ne valide rien', function () {
    $nobody = mandatePlayer($this->map['cityA']);

    expect($this->authority->customsDeciderLevel($nobody, $this->map['provinceA']))->toBeNull()
        ->and($this->authority->customsDeciderScope($nobody))->toBeNull();
});

test('la portée de validation passe au candidat suivant quand la province du poste a déjà son prévôt', function () {
    // Capitaine en Artois, où un prévôt est connu : le niveau 2 est éteint là. Maire en Berry, où personne n'est connu : c'est là qu'il valide.
    ($this->seat)('prevot_des_marechaux');
    $character = ($this->seat)('capitaine');
    approvedMayor($character, $this->map['cityB'], '2026-05-01');
    $scope = $this->authority->customsDeciderScope($character);

    expect($this->authority->customsDeciderLevel($character, $this->map['provinceA']))->toBeNull()
        ->and($this->authority->customsDeciderLevel($character, $this->map['provinceB']))->toBe(2)
        ->and($scope['level'])->toBe(2)
        ->and($scope['province']->id)->toBe($this->map['provinceB']->id);
});

// ─── Rôle de sécurité sans poste du conseil ────────────────────────────────────────────────

test('securityScope : aucun poste, aucune mairie, aucun accès de douanier = aucun rôle', function () {
    expect($this->authority->securityScope(mandatePlayer($this->map['cityA'])))->toBeNull();
});

test('securityScope : un maire seul a sa ville, sans poste ni accès de douanier', function () {
    $mayor = mandatePlayer($this->map['cityA']);
    approvedMayor($mayor, $this->map['cityB'], '2026-05-01');
    $scope = $this->authority->securityScope($mayor);

    expect($scope['province']->id)->toBe($this->map['provinceB']->id)
        ->and($scope['office'])->toBeNull()
        ->and($scope['mayor_city']->id)->toBe($this->map['cityB']->id)
        ->and($scope['customs'])->toBeNull();
});

test('securityScope : un douanier seul a sa province, sans poste ni mairie', function () {
    $applicant = mandatePlayer($this->map['cityA']);
    $officer = app(CustomsOfficers::class)->request($applicant, $this->map['cityB']);
    app(CustomsOfficers::class)->decideAsAdmin($officer, true);
    $scope = $this->authority->securityScope($applicant);

    expect($scope['province']->id)->toBe($this->map['provinceB']->id)
        ->and($scope['office'])->toBeNull()
        ->and($scope['mayor_city'])->toBeNull()
        ->and($scope['customs']->id)->toBe($officer->id);
});

test('securityScope : le poste du conseil donne la province ; la mairie ne compte que dans la MÊME province', function (string $mayorCity, bool $sameProvince) {
    $character = ($this->seat)('juge');
    approvedMayor($character, $this->map[$mayorCity], '2026-05-01');
    $scope = $this->authority->securityScope($character);

    expect($scope['province']->id)->toBe($this->map['provinceA']->id)
        ->and($scope['office'])->toBe('juge')
        ->and($scope['mayor_city']?->id)->toBe($sameProvince ? $this->map[$mayorCity]->id : null);
})->with([
    'maire dans la même province' => ['cityA2', true],
    'maire dans une autre province' => ['cityB', false],
]);

// ─── Mandats passés : relations chargées, dernier poste ────────────────────────────────────

test('lastMineReaderOffice rend le poste de lecture du mandat, ou rien quand le mandat n\'en a pas', function () {
    $bailli = ($this->seat)('bailli');
    $judge = ($this->seat)('juge');
    $baillyMandate = $this->authority->activeCouncilMandate($bailli)->load('officePeriods');
    $judgeMandate = $this->authority->activeCouncilMandate($judge)->load('officePeriods');

    expect($this->authority->lastMineReaderOffice($baillyMandate)?->key)->toBe('bailli')
        ->and($this->authority->lastMineReaderOffice($judgeMandate))->toBeNull();
});

test('les mandats passés arrivent avec leur province, leurs périodes de poste et le poste de chacune', function () {
    $bailli = ($this->seat)('bailli');
    atGameTime('2026-09-01 12:00'); // le mandat est fini, l'attente du successeur aussi

    $mine = $this->authority->pastMineReaderMandates($bailli);
    $livestock = $this->authority->pastLivestockReaderMandates($bailli);

    expect($mine)->toHaveCount(1)
        ->and($mine->first()->relationLoaded('province'))->toBeTrue()
        ->and($mine->first()->relationLoaded('officePeriods'))->toBeTrue()
        ->and($mine->first()->officePeriods->every(fn ($period) => $period->relationLoaded('office')))->toBeTrue()
        ->and($livestock)->toHaveCount(1)
        ->and($livestock->first()->relationLoaded('province'))->toBeTrue();
});

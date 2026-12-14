<?php

use App\Models\AnimActivityType;
use App\Models\Character;
use App\Models\CharacterInventorySettings;
use App\Models\City;
use App\Models\CityInventorySettings;
use App\Models\CouncilMandate;
use App\Models\CouncilOffice;
use App\Models\CouncilOfficePeriod;
use App\Models\CustomsOfficer;
use App\Models\CustomsReport;
use App\Models\CustomsWatchlistEntry;
use App\Models\LivestockBirth;
use App\Models\MayorMandate;
use App\Models\MineReport;
use App\Models\Province;
use App\Models\ProvinceSecuritySettings;
use App\Models\User;
use App\Services\DashboardJournal;
use App\Services\DecodeProposals;
use App\Services\DecodeWorkflow;
use App\Services\RewardsGridWorkflow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
| Journal du tableau de bord, manche 2 lot 2 : toute action faite avec un compte (Salle des gardes, inventaire de ville, relevés,
| mandats, adresses) y figure — QUI, OÙ, QUAND, jamais le contenu. Chaque événement est daté par sa colonne et n'est là que dans
| la fenêtre de 30 jours. Les tests voisins (DashboardJournalTest, DashboardSpecificTest, DashboardJournalColumnsTest) ne sont pas
| modifiés ; les aides de ce fichier portent le préfixe « jaa ».
|
| L'horloge est figée en UTC : la borne des 30 jours est comparée à des dates stockées en UTC.
*/

afterEach(fn () => Carbon::setTestNow());

// ─── Aides ──────────────────────────────────────────────────────────────────────────────────────

function jaaFreeze(): Carbon
{
    Carbon::setTestNow(Carbon::parse('2026-12-14 12:00:00', 'UTC'));

    return Carbon::now();
}

function jaaGet($test, User $admin, string $query = '')
{
    return $test->actingAs($admin)->get('/dashboard'.$query)->assertOk();
}

/** @return list<string> */
function jaaTexts($response): array
{
    return $response->viewData('recentActivity')->pluck('text')->all();
}

/** L'événement dont le texte est exactement $text, ou échec explicite. */
function jaaEvent($response, string $text): array
{
    $event = $response->viewData('recentActivity')->firstWhere('text', $text);
    expect($event)->not->toBeNull("aucun événement du journal ne dit « $text »");

    return $event;
}

function jaaCount($response, string $prefix): int
{
    return $response->viewData('recentActivity')->filter(fn ($e) => str_starts_with($e['text'], $prefix))->count();
}

function jaaPlayer(array $map, string $pseudo): Character
{
    return mandatePlayer($map['cityA'], ['pseudo' => $pseudo]);
}

/** Une demande de douanier (en attente par défaut), dont toutes les dates sont hors fenêtre sauf celles données. */
function jaaOfficer(array $map, Character $subject, array $attributes = []): CustomsOfficer
{
    $old = Carbon::now()->subDays(100);

    return CustomsOfficer::create($attributes + [
        'character_id' => $subject->id, 'province_id' => $map['provinceA']->id, 'city_id' => $map['cityA']->id,
        'status' => CustomsOfficer::PENDING, 'active' => null, 'created_at' => $old, 'updated_at' => $old,
    ]);
}

/** Un mandat de maire approuvé, en cours, sans date récente : seules les dates passées en attributs font un événement. */
function jaaMayor(array $map, Character $character, array $attributes = []): MayorMandate
{
    $old = Carbon::now()->subDays(100);

    return MayorMandate::create($attributes + [
        'character_id' => $character->id, 'city_id' => $map['cityA']->id, 'status' => 'approved',
        'declared_started_at' => $old->toDateString(), 'started_at' => $old->toDateString(), 'announcement_url' => 'https://forum.example/m',
        'in_office_from' => $old, 'holds_until' => Carbon::now()->addDays(60), 'created_at' => $old, 'updated_at' => $old,
    ]);
}

function jaaCouncil(array $map, Character $character, array $attributes = []): CouncilMandate
{
    $old = Carbon::now()->subDays(100);

    return CouncilMandate::create($attributes + [
        'character_id' => $character->id, 'province_id' => $map['provinceA']->id, 'status' => 'approved',
        'declared_started_at' => $old->toDateString(), 'started_at' => $old->toDateString(), 'announcement_url' => 'https://forum.example/c',
        'in_office_from' => $old, 'holds_until' => Carbon::now()->addDays(60), 'created_at' => $old, 'updated_at' => $old,
    ]);
}

function jaaPeriod(CouncilMandate $mandate, string $office, Carbon $start, Carbon $end): CouncilOfficePeriod
{
    return CouncilOfficePeriod::create([
        'council_mandate_id' => $mandate->id, 'council_office_id' => CouncilOffice::where('key', $office)->value('id'),
        'started_at' => $start, 'ended_at' => $end, 'end_reason' => 'fin_du_mandat',
    ]);
}

/**
 * Les sources signées ou datées de ce lot. `make($map, $who, $at, $i)` crée UNE ligne dont seul l'événement de la source tombe à $at
 * (les autres dates sont hors fenêtre) ; $who est le personnage nommé dans le texte (auteur, ou demandeur pour une demande) ;
 * `match` est une expression où {P} est ce pseudo ; `nullable` dit si la colonne d'auteur peut être nulle.
 *
 * @return array<string, array{make: Closure, match: string, nullable: bool}>
 */
function jaaSources(): array
{
    $day = fn (int $i) => Carbon::parse('2026-01-01')->addDays($i)->toDateString();

    return [
        'bilan de défense' => ['nullable' => true, 'match' => '/^Bilan de défense saisi : Arras par {P}$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => CustomsReport::create([
                'city_id' => $map['cityA']->id, 'reported_on' => $day($i), 'character_id' => $who?->id, 'author_role' => 'customs',
                'payload' => ['sections' => []], 'active' => true, 'created_at' => $at, 'updated_at' => $at,
            ])],
        'entrée de liste' => ['nullable' => true, 'match' => '/^Entrée ajoutée à une liste : Artois par {P}$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => CustomsWatchlistEntry::create([
                'province_id' => $map['provinceA']->id, 'colour' => CustomsWatchlistEntry::RED, 'added_on' => $day($i),
                'payload' => ['pseudo' => 'x', 'reason' => 'y'], 'added_by_character_id' => $who?->id, 'created_at' => $at, 'updated_at' => $at,
            ])],
        'demande de douanier' => ['nullable' => false, 'match' => '/^Demande de douanier : Arras par {P}$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => jaaOfficer($map, $who, ['created_at' => $at, 'updated_at' => $at])],
        'douanier validé' => ['nullable' => false, 'match' => '/^Douanier validé : .* \(Arras\) par {P}$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => jaaOfficer($map, jaaPlayer($map, "Sujet-v$i"), [
                'status' => CustomsOfficer::APPROVED, 'decided_at' => $at, 'decided_by_character_id' => $who?->id, 'decision_level' => 1,
            ])],
        'douanier révoqué' => ['nullable' => false, 'match' => '/^Douanier révoqué : .* \(Arras\) par {P}$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => jaaOfficer($map, jaaPlayer($map, "Sujet-r$i"), [
                'status' => CustomsOfficer::REVOKED, 'revoked_at' => $at, 'revoked_by_character_id' => $who?->id, 'revocation_reason' => CustomsOfficer::REASON_PRIMARY,
            ])],
        'réglage des douaniers' => ['nullable' => true, 'match' => '/^Réglage des douaniers modifié : .* par {P}$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => ProvinceSecuritySettings::create([
                'province_id' => Province::factory()->create(['province_name' => "Prov-$i"])->id, 'customs_inactivity_days' => 100,
                'updated_by_character_id' => $who?->id, 'created_at' => Carbon::now()->subDays(100), 'updated_at' => $at,
            ])],
        'inventaire de ville' => ['nullable' => true, 'match' => '/^Inventaire enregistré : .* par {P}$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => CityInventorySettings::create([
                'city_id' => City::factory()->create(['province_id' => $map['provinceA']->id, 'city_name' => "Ville-$i"])->id,
                'data' => ['categories' => []], 'version' => 1, 'inventory' => 'texte', 'inventory_saved_at' => $at,
                'updated_by_character_id' => $who?->id, 'created_at' => $at, 'updated_at' => $at,
            ])],
        'relevé de mines' => ['nullable' => true, 'match' => '/^Relevé mines : Artois par {P}$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => MineReport::create([
                'province_id' => $map['provinceA']->id, 'reported_at' => $day($i), 'character_id' => $who?->id, 'office_key' => 'commissaire_mines',
                'payload' => ['raw' => 'x', 'prices' => [], 'rate' => 0.5], 'active' => true, 'created_at' => $at, 'updated_at' => $at,
            ])],
        'demande de mandat' => ['nullable' => false, 'match' => '/^Demande de mandat : {P} \(maire — Arras\)$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => jaaMayor($map, $who, ['status' => 'pending', 'created_at' => $at, 'updated_at' => $at])],
        'mandat refusé' => ['nullable' => false, 'match' => '/^Mandat refusé : {P} \(maire — Arras\)$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => jaaMayor($map, $who, ['status' => 'rejected', 'processed_at' => $at])],
        'mandat révoqué' => ['nullable' => false, 'match' => '/^Mandat révoqué : {P} \(conseiller — Artois\)$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => jaaCouncil($map, $who, ['status' => 'revoked', 'revoked_at' => $at])],
        'poste déclaré' => ['nullable' => false, 'match' => '/^Poste déclaré : {P} \(Bailli — Artois\)$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => jaaCouncil($map, $who, [
                'pending_office_id' => CouncilOffice::where('key', 'bailli')->value('id'), 'office_requested_at' => $at,
            ])],
        'poste pris' => ['nullable' => false, 'match' => '/^Poste pris : {P} \(Juge — Artois\)$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => jaaPeriod(jaaCouncil($map, $who), 'juge', $at, Carbon::now()->addDays(40))],
        'poste quitté' => ['nullable' => false, 'match' => '/^Poste quitté : {P} \(Procureur — Artois\)$/u',
            'make' => fn (array $map, ?Character $who, Carbon $at, int $i) => jaaPeriod(jaaCouncil($map, $who), 'procureur', $at->copy()->subDays(100), $at)],
    ];
}

/** @return list<array{0: Closure, 1: string}> */
function jaaDataset(bool $onlyNullable = false): array
{
    return collect(jaaSources())
        ->filter(fn ($s) => ! $onlyNullable || $s['nullable'])
        ->map(fn ($s) => [$s['make'], $s['match']])
        ->all();
}

/** Combien de lignes du journal collent à l'expression, {P} remplacé par le pseudo. */
function jaaMatches(array $texts, string $pattern, string $pseudo): int
{
    $regex = str_replace('{P}', preg_quote($pseudo, '/'), $pattern);

    return count(array_filter($texts, fn (string $t) => preg_match($regex, $t) === 1));
}

/** Les requêtes SQL envoyées pendant $callback. @return list<string> */
function jaaQueries(Closure $callback): array
{
    $sql = [];
    DB::listen(function ($query) use (&$sql) {
        $sql[] = $query->sql;
    });
    $callback();

    return $sql;
}

// ─── Fenêtre de 30 jours, pour chaque source de ce lot ─────────────────────────────────────────

test('chaque source de ce lot est datée de sa colonne et ne montre que les 30 derniers jours (29 jours oui, 30 jours moins une minute oui, plus une minute non, 31 jours non)', function (Closure $make, string $pattern) {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();

    $cases = [
        'Dedans29' => $now->copy()->subDays(29),
        'DedansBorne' => $now->copy()->subDays(DashboardJournal::DAYS)->addMinute(),
        'HorsBorne' => $now->copy()->subDays(DashboardJournal::DAYS)->subMinute(),
        'Hors31' => $now->copy()->subDays(31),
    ];
    $i = 0;
    foreach ($cases as $pseudo => $at) {
        $make($map, jaaPlayer($map, $pseudo), $at, $i++);
    }

    $texts = jaaTexts(jaaGet($this, $admin));

    expect(jaaMatches($texts, $pattern, 'Dedans29'))->toBe(1)
        ->and(jaaMatches($texts, $pattern, 'DedansBorne'))->toBe(1)
        ->and(jaaMatches($texts, $pattern, 'HorsBorne'))->toBe(0)
        ->and(jaaMatches($texts, $pattern, 'Hors31'))->toBe(0);
})->with(fn () => jaaDataset());

// ─── A. Sécurité ────────────────────────────────────────────────────────────────────────────────

test('A1 : un bilan de défense saisi dit la ville et l\'auteur, daté de created_at, dans le domaine Sécurité en rouge', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $author = jaaPlayer($map, 'Garde');
    $at = $now->copy()->subDays(3)->setTime(9, 30);

    CustomsReport::create([
        'city_id' => $map['cityA']->id, 'reported_on' => '2026-12-11', 'character_id' => $author->id, 'author_role' => 'customs',
        'payload' => ['sections' => []], 'active' => true, 'created_at' => $at, 'updated_at' => $now,
    ]);

    $event = jaaEvent(jaaGet($this, $admin), 'Bilan de défense saisi : Arras par Garde');

    expect($event['date']->equalTo($at))->toBeTrue()
        ->and($event['domain'])->toBe('security')
        ->and($event['color'])->toBe('text-red-400');
});

test('A2 : un bilan qui en remplace un autre dit « complété ou corrigé » ; l\'ancien garde « saisi » ; deux lignes en tout', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $oldAuthor = jaaPlayer($map, 'Ancien');
    $newAuthor = jaaPlayer($map, 'Nouveau');
    $oldAt = $now->copy()->subDays(2);
    $newAt = $now->copy()->subDay();

    $new = CustomsReport::create([
        'city_id' => $map['cityA']->id, 'reported_on' => '2026-12-13', 'character_id' => $newAuthor->id, 'author_role' => 'customs',
        'payload' => ['sections' => []], 'active' => true, 'created_at' => $newAt, 'updated_at' => $newAt,
    ]);
    CustomsReport::create([
        'city_id' => $map['cityA']->id, 'reported_on' => '2026-12-13', 'character_id' => $oldAuthor->id, 'author_role' => 'customs',
        'payload' => ['sections' => []], 'active' => null, 'replaced_by_id' => $new->id, 'replaced_at' => $newAt,
        'created_at' => $oldAt, 'updated_at' => $oldAt,
    ]);

    $response = jaaGet($this, $admin);
    $texts = jaaTexts($response);

    expect(jaaEvent($response, 'Bilan de défense saisi : Arras par Ancien')['date']->equalTo($oldAt))->toBeTrue()
        ->and(jaaEvent($response, 'Bilan de défense complété ou corrigé : Arras par Nouveau')['date']->equalTo($newAt))->toBeTrue()
        ->and($texts)->not->toContain('Bilan de défense saisi : Arras par Nouveau')
        ->and($texts)->not->toContain('Bilan de défense complété ou corrigé : Arras par Ancien')
        ->and(jaaCount($response, 'Bilan de défense'))->toBe(2);
});

test('A3 : une entrée de liste rouge et une entrée de liste verte donnent le même texte, sans couleur, et le journal ne lit pas la colonne colour', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $chief = jaaPlayer($map, 'Chef');
    $redAt = $now->copy()->subDays(2);
    $greenAt = $now->copy()->subDay();

    foreach ([[CustomsWatchlistEntry::RED, $redAt], [CustomsWatchlistEntry::GREEN, $greenAt]] as [$colour, $at]) {
        CustomsWatchlistEntry::create([
            'province_id' => $map['provinceA']->id, 'colour' => $colour, 'added_on' => $at->toDateString(),
            'payload' => ['pseudo' => 'Quelquun', 'reason' => 'Une raison'], 'added_by_character_id' => $chief->id,
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    $response = null;
    $sql = jaaQueries(function () use (&$response, $admin) {
        $response = jaaGet($this, $admin);
    });

    $text = 'Entrée ajoutée à une liste : Artois par Chef';
    $events = $response->viewData('recentActivity')->where('text', $text);

    expect($events)->toHaveCount(2)
        ->and($events->every(fn ($e) => $e['domain'] === 'security' && $e['color'] === 'text-red-400'))->toBeTrue()
        ->and($events->pluck('date')->map->getTimestamp()->sort()->values()->all())->toBe([$redAt->getTimestamp(), $greenAt->getTimestamp()])
        ->and(jaaCount($response, 'Entrée ajoutée'))->toBe(2);

    $onTable = array_values(array_filter($sql, fn (string $q) => str_contains($q, 'customs_watchlist_entries')));
    expect($onTable)->not->toBeEmpty();
    foreach ($onTable as $query) {
        expect($query)->not->toContain('colour');
    }
});

test('A4 : une demande de douanier garde sa ligne, datée de created_at, quel que soit son statut d\'aujourd\'hui', function (string $status) {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $applicant = jaaPlayer($map, 'Candidat');
    $at = $now->copy()->subDays(4);

    jaaOfficer($map, $applicant, ['status' => $status, 'created_at' => $at, 'updated_at' => $at]);

    $response = jaaGet($this, $admin);
    $event = jaaEvent($response, 'Demande de douanier : Arras par Candidat');

    expect($event['date']->equalTo($at))->toBeTrue()
        ->and($event['domain'])->toBe('security')
        // Ni décision ni révocation n'est datée : la seule ligne de ce douanier est sa demande.
        ->and(jaaCount($response, 'Douanier '))->toBe(0)
        ->and(jaaCount($response, 'Demande de douanier'))->toBe(1);
})->with([CustomsOfficer::PENDING, CustomsOfficer::APPROVED, CustomsOfficer::REJECTED, CustomsOfficer::REVOKED]);

test('A5 : un douanier validé ou refusé dit qui a décidé, daté de decided_at ; au niveau 3, « par l\'administration »', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $chief = jaaPlayer($map, 'Chef');
    $approvedAt = $now->copy()->subDays(5);
    $rejectedAt = $now->copy()->subDays(4);
    $adminAt = $now->copy()->subDays(3);

    jaaOfficer($map, jaaPlayer($map, 'Valide'), [
        'status' => CustomsOfficer::APPROVED, 'decided_at' => $approvedAt, 'decided_by_character_id' => $chief->id, 'decision_level' => 1,
    ]);
    jaaOfficer($map, jaaPlayer($map, 'Refuse'), [
        'status' => CustomsOfficer::REJECTED, 'decided_at' => $rejectedAt, 'decided_by_character_id' => $chief->id, 'decision_level' => 2,
    ]);
    // Niveau 3 : même avec un personnage inscrit comme décideur, la ligne dit l'administration.
    jaaOfficer($map, jaaPlayer($map, 'Admin'), [
        'status' => CustomsOfficer::APPROVED, 'decided_at' => $adminAt, 'decided_by_character_id' => $chief->id, 'decision_level' => 3,
    ]);

    $response = jaaGet($this, $admin);
    $texts = jaaTexts($response);

    expect(jaaEvent($response, 'Douanier validé : Valide (Arras) par Chef')['date']->equalTo($approvedAt))->toBeTrue()
        ->and(jaaEvent($response, 'Douanier refusé : Refuse (Arras) par Chef')['date']->equalTo($rejectedAt))->toBeTrue()
        ->and(jaaEvent($response, 'Douanier validé : Admin (Arras) par l\'administration')['date']->equalTo($adminAt))->toBeTrue()
        ->and($texts)->not->toContain('Douanier validé : Admin (Arras) par Chef')
        ->and($texts)->not->toContain('Douanier refusé : Valide (Arras) par Chef')
        ->and(jaaEvent($response, 'Douanier validé : Valide (Arras) par Chef')['domain'])->toBe('security');
});

test('A6 : un douanier révoqué est daté de revoked_at ; inactivité et administration n\'ont pas de personnage, jamais « personnage supprimé »', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $chief = jaaPlayer($map, 'Chef');
    $revoked = [
        'Parchef' => [CustomsOfficer::REASON_PRIMARY, $chief->id],
        'Inactif' => [CustomsOfficer::REASON_INACTIVITY, null],
        'Banni' => [CustomsOfficer::REASON_ADMIN, null],
    ];

    $dates = [];
    $i = 1;
    foreach ($revoked as $pseudo => [$reason, $by]) {
        $dates[$pseudo] = $now->copy()->subDays($i++);
        jaaOfficer($map, jaaPlayer($map, $pseudo), [
            'status' => CustomsOfficer::REVOKED, 'revoked_at' => $dates[$pseudo], 'revoked_by_character_id' => $by, 'revocation_reason' => $reason,
        ]);
    }
    // Le douanier qui se retire lui-même nomme son propre personnage.
    $self = jaaPlayer($map, 'Retire');
    jaaOfficer($map, $self, [
        'status' => CustomsOfficer::REVOKED, 'revoked_at' => $now->copy()->subDays(5), 'revoked_by_character_id' => $self->id,
        'revocation_reason' => CustomsOfficer::REASON_SELF,
    ]);

    $response = jaaGet($this, $admin);
    $texts = jaaTexts($response);

    expect(jaaEvent($response, 'Douanier révoqué : Parchef (Arras) par Chef')['date']->equalTo($dates['Parchef']))->toBeTrue()
        ->and(jaaEvent($response, 'Douanier révoqué : Inactif (Arras) pour inactivité')['date']->equalTo($dates['Inactif']))->toBeTrue()
        ->and(jaaEvent($response, 'Douanier révoqué : Banni (Arras) par l\'administration')['date']->equalTo($dates['Banni']))->toBeTrue()
        ->and($texts)->toContain('Douanier révoqué : Retire (Arras) par Retire')
        ->and(implode("\n", array_filter($texts, fn ($t) => str_starts_with($t, 'Douanier révoqué'))))->not->toContain('personnage supprimé');
});

test('A7 : le réglage des douaniers dit la province et l\'auteur, daté de updated_at, sans la valeur réglée', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $chief = jaaPlayer($map, 'Chef');
    $at = $now->copy()->subDays(2);

    ProvinceSecuritySettings::create([
        'province_id' => $map['provinceA']->id, 'customs_inactivity_days' => 291, 'updated_by_character_id' => $chief->id,
        'created_at' => $now->copy()->subDays(10), 'updated_at' => $at,
    ]);

    $sql = [];
    $response = null;
    $sql = jaaQueries(function () use (&$response, $admin) {
        $response = jaaGet($this, $admin);
    });
    $event = jaaEvent($response, 'Réglage des douaniers modifié : Artois par Chef');

    expect($event['date']->equalTo($at))->toBeTrue()
        ->and($event['domain'])->toBe('security')
        ->and(implode("\n", jaaTexts($response)))->not->toContain('291');

    $onTable = array_values(array_filter($sql, fn (string $q) => str_contains($q, 'province_security_settings')));
    expect($onTable)->not->toBeEmpty();
    foreach ($onTable as $query) {
        expect($query)->not->toContain('customs_inactivity_days');
    }
});

test('A8 : ?domain=security ne montre que les lignes de sécurité, ?domain=economy n\'en montre aucune ; la page porte le lien « Sécurité »', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $author = jaaPlayer($map, 'Garde');
    $at = $now->copy()->subDay();

    CustomsReport::create([
        'city_id' => $map['cityA']->id, 'reported_on' => '2026-12-13', 'character_id' => $author->id, 'author_role' => 'customs',
        'payload' => ['sections' => []], 'active' => true, 'created_at' => $at, 'updated_at' => $at,
    ]);
    jaaOfficer($map, $author, ['created_at' => $at, 'updated_at' => $at]);
    LivestockBirth::create([
        'province_id' => $map['provinceA']->id, 'born_on' => '2026-12-12', 'character_id' => $author->id,
        'payload' => ['species' => 'cow'], 'created_at' => $at, 'updated_at' => $at,
    ]);

    $security = jaaGet($this, $admin, '?domain=security');
    $economy = jaaGet($this, $admin, '?domain=economy');
    $securityTexts = jaaTexts($security);

    expect($securityTexts)->toContain('Bilan de défense saisi : Arras par Garde')
        ->and($securityTexts)->toContain('Demande de douanier : Arras par Garde')
        ->and($security->viewData('recentActivity')->pluck('domain')->unique()->values()->all())->toBe(['security'])
        ->and($securityTexts)->not->toContain('Naissance déclarée : Artois par Garde')
        // Témoin : l'économie, elle, a sa ligne ; et aucune de celles de la sécurité.
        ->and(jaaTexts($economy))->toContain('Naissance déclarée : Artois par Garde')
        ->and($economy->viewData('recentActivity')->pluck('domain')->unique()->values()->all())->toBe(['economy'])
        ->and(jaaCount($economy, 'Bilan de défense'))->toBe(0)
        ->and(jaaCount($economy, 'Demande de douanier'))->toBe(0);

    expect(preg_match('/<nav[^>]*data-testid="journal-filter".*?<\/nav>/s', $security->getContent(), $nav))->toBe(1)
        ->and($nav[0])->toMatch('/<a\s+href="[^"]*domain=security[^"]*"[^>]*>\s*Sécurité\s*<\/a>/su');
});

test('A9 : jamais le contenu — ni bilan, ni pseudo ou raison d\'une liste dans la page, et aucune requête du journal ne lit payload ni ne fait select *', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $author = jaaPlayer($map, 'Garde');
    $at = $now->copy()->subDay();

    CustomsReport::create([
        'city_id' => $map['cityA']->id, 'reported_on' => '2026-12-13', 'character_id' => $author->id, 'author_role' => 'customs',
        'payload' => ['sections' => ['guet' => 'SECRET-TEXTE-DU-BILAN']], 'active' => true, 'created_at' => $at, 'updated_at' => $at,
    ]);
    CustomsWatchlistEntry::create([
        'province_id' => $map['provinceA']->id, 'colour' => CustomsWatchlistEntry::GREEN, 'added_on' => '2026-12-13',
        'payload' => ['pseudo' => 'SECRET-PSEUDO-LISTE', 'reason' => 'SECRET-RAISON-LISTE'], 'added_by_character_id' => $author->id,
        'created_at' => $at, 'updated_at' => $at,
    ]);

    $response = null;
    $sql = jaaQueries(function () use (&$response, $admin) {
        $response = jaaGet($this, $admin);
    });

    // La lecture a eu lieu : le fait, le lieu et l'auteur sont là.
    expect(jaaTexts($response))->toContain('Bilan de défense saisi : Arras par Garde')
        ->and(jaaTexts($response))->toContain('Entrée ajoutée à une liste : Artois par Garde');
    foreach (['SECRET-TEXTE-DU-BILAN', 'SECRET-PSEUDO-LISTE', 'SECRET-RAISON-LISTE'] as $secret) {
        $response->assertDontSee($secret);
    }

    foreach (['customs_reports', 'customs_watchlist_entries'] as $table) {
        $onTable = array_values(array_filter($sql, fn (string $q) => preg_match('/\bfrom\s+["`]?'.$table.'["`]?/i', $q) === 1));
        expect($onTable)->not->toBeEmpty("aucune requête du journal sur $table");
        foreach ($onTable as $query) {
            expect($query)->not->toContain('payload')
                ->and($query)->not->toMatch('/^select\s+(\S+\.)?\*/i');
        }
    }
});

// ─── B. Économie ────────────────────────────────────────────────────────────────────────────────

test('B10 : l\'inventaire d\'une ville est signé si updated_at est entre inventory_saved_at et + 2 secondes ; à + 3 secondes ou avant, la ligne ne sort pas', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $saved = $now->copy()->subDays(2)->setTime(8, 0);
    $tolerance = DashboardJournal::INVENTORY_AUTHOR_TOLERANCE;
    $lens = City::factory()->create(['province_id' => $map['provinceA']->id, 'city_name' => 'Lens']);

    expect($tolerance)->toBe(2);

    $cases = [
        // ville => [écart de updated_at, auteur]
        [$map['cityA'], 0, 'Zero'],
        [$map['cityA2'], $tolerance, 'DeuxSecondes'],
        [$map['cityB'], $tolerance + 1, 'TroisSecondes'],
        [$lens, -1, 'Avant'],
    ];
    foreach ($cases as [$city, $gap, $pseudo]) {
        CityInventorySettings::create([
            'city_id' => $city->id, 'data' => ['categories' => []], 'version' => 1, 'inventory' => 'SECRET-INVENTAIRE',
            'inventory_saved_at' => $saved, 'updated_by_character_id' => jaaPlayer($map, $pseudo)->id,
            'created_at' => $saved->copy()->subDay(), 'updated_at' => $saved->copy()->addSeconds($gap),
        ]);
    }

    $response = jaaGet($this, $admin);
    $texts = jaaTexts($response);

    $zero = jaaEvent($response, 'Inventaire enregistré : Arras par Zero');
    $two = jaaEvent($response, 'Inventaire enregistré : Béthune par DeuxSecondes');

    expect($zero['date']->equalTo($saved))->toBeTrue()
        ->and($zero['domain'])->toBe('economy')
        ->and($two['date']->equalTo($saved))->toBeTrue()
        ->and($texts)->not->toContain('Inventaire enregistré : Bourges par TroisSecondes')
        ->and($texts)->not->toContain('Inventaire enregistré : Lens par Avant')
        ->and(jaaCount($response, 'Inventaire enregistré'))->toBe(2);
    $response->assertDontSee('SECRET-INVENTAIRE');
});

test('B11 : l\'inventaire d\'un personnage ne donne aucune ligne et le journal n\'envoie aucune requête sur sa table', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $owner = jaaPlayer($map, 'Proprio');

    // Témoin : celui d'une ville, enregistré à l'instant, a sa ligne.
    CityInventorySettings::create([
        'city_id' => $map['cityA']->id, 'data' => ['categories' => []], 'version' => 1, 'inventory' => 'texte',
        'inventory_saved_at' => $now, 'updated_by_character_id' => $owner->id, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $before = app(DashboardJournal::class)->read()['events']->pluck('text')->all();
    expect($before)->toContain('Inventaire enregistré : Arras par Proprio');

    CharacterInventorySettings::create([
        'character_id' => $owner->id, 'data' => ['categories' => []], 'version' => 1, 'inventory' => 'SECRET-PERSO',
        'inventory_saved_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);

    $after = [];
    $sql = jaaQueries(function () use (&$after) {
        $after = app(DashboardJournal::class)->read()['events']->pluck('text')->all();
    });

    expect($after)->toBe($before)
        ->and(jaaCount(jaaGet($this, $admin), 'Inventaire enregistré'))->toBe(1)
        ->and(array_values(array_filter($sql, fn (string $q) => str_contains($q, 'character_inventory_settings'))))->toBe([])
        // La lecture a bien eu lieu : la table de la ville, elle, a été interrogée.
        ->and(array_values(array_filter($sql, fn (string $q) => str_contains($q, 'city_inventory_settings'))))->not->toBeEmpty();
});

test('B12 : un relevé de mines qui en remplace un autre dit « remplacé » ; l\'ancien garde « Relevé mines »', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $oldAt = $now->copy()->subDays(2);
    $newAt = $now->copy()->subDay();

    $new = MineReport::create([
        'province_id' => $map['provinceA']->id, 'reported_at' => '2026-12-13', 'character_id' => jaaPlayer($map, 'Nouveau')->id,
        'office_key' => 'commissaire_mines', 'payload' => ['raw' => 'x'], 'active' => true, 'created_at' => $newAt, 'updated_at' => $newAt,
    ]);
    MineReport::create([
        'province_id' => $map['provinceA']->id, 'reported_at' => '2026-12-13', 'character_id' => jaaPlayer($map, 'Ancien')->id,
        'office_key' => 'commissaire_mines', 'payload' => ['raw' => 'y'], 'active' => null, 'replaced_by_id' => $new->id,
        'replaced_at' => $newAt, 'created_at' => $oldAt, 'updated_at' => $oldAt,
    ]);

    $response = jaaGet($this, $admin);
    $texts = jaaTexts($response);

    expect(jaaEvent($response, 'Relevé mines remplacé : Artois par Nouveau')['date']->equalTo($newAt))->toBeTrue()
        ->and(jaaEvent($response, 'Relevé mines : Artois par Ancien')['date']->equalTo($oldAt))->toBeTrue()
        ->and($texts)->not->toContain('Relevé mines : Artois par Nouveau')
        ->and($texts)->not->toContain('Relevé mines remplacé : Artois par Ancien')
        ->and(jaaCount($response, 'Relevé mines'))->toBe(2);
});

// ─── C. Mandats ─────────────────────────────────────────────────────────────────────────────────

test('C13 : une demande de mandat garde sa ligne datée de created_at une fois traitée ; son lien ne mène aux demandes en attente que si elle attend', function (string $kind, string $type, string $place) {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $create = $kind === 'mayor' ? 'jaaMayor' : 'jaaCouncil';

    $dates = [];
    $i = 1;
    foreach (['pending', 'approved', 'rejected', 'revoked'] as $status) {
        $dates[$status] = $now->copy()->subDays($i++);
        $create($map, jaaPlayer($map, "Dem-$kind-$status"), ['status' => $status, 'created_at' => $dates[$status], 'updated_at' => $dates[$status]]);
    }

    $response = jaaGet($this, $admin);

    foreach ($dates as $status => $at) {
        $event = jaaEvent($response, "Demande de mandat : Dem-$kind-$status ($type — $place)");
        expect($event['date']->equalTo($at))->toBeTrue("date de la demande $status")
            ->and($event['domain'])->toBe('mandates');
        $status === 'pending'
            ? expect($event['url'])->toBe(route('mandates.pending'))
            : expect($event['url'])->toBeNull("la demande $status ne mène plus aux demandes en attente");
    }
})->with([
    'maire' => ['mayor', 'maire', 'Arras'],
    'conseiller' => ['council', 'conseiller', 'Artois'],
]);

test('C14 : un mandat refusé est daté de processed_at, un mandat révoqué de revoked_at', function (string $kind, string $type, string $place) {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $create = $kind === 'mayor' ? 'jaaMayor' : 'jaaCouncil';
    $rejectedAt = $now->copy()->subDays(6)->setTime(14, 5);
    $revokedAt = $now->copy()->subDays(3)->setTime(16, 40);

    // Les créations sont hors fenêtre : les seules dates récentes sont celles du refus et de la révocation.
    $create($map, jaaPlayer($map, 'Refuse'), ['status' => 'rejected', 'processed_at' => $rejectedAt]);
    $create($map, jaaPlayer($map, 'Revoque'), ['status' => 'revoked', 'revoked_at' => $revokedAt, 'processed_at' => $now->copy()->subDays(90)]);
    // Témoin : un mandat approuvé, ni refusé ni révoqué, n'a aucune de ces deux lignes.
    $create($map, jaaPlayer($map, 'Tranquille'), ['status' => 'approved']);

    $response = jaaGet($this, $admin);
    $texts = jaaTexts($response);

    expect(jaaEvent($response, "Mandat refusé : Refuse ($type — $place)")['date']->equalTo($rejectedAt))->toBeTrue()
        ->and(jaaEvent($response, "Mandat révoqué : Revoque ($type — $place)")['date']->equalTo($revokedAt))->toBeTrue()
        ->and($texts)->not->toContain("Mandat révoqué : Refuse ($type — $place)")
        ->and($texts)->not->toContain("Mandat refusé : Revoque ($type — $place)")
        ->and(jaaCount($response, 'Mandat refusé'))->toBe(1)
        ->and(jaaCount($response, 'Mandat révoqué'))->toBe(1);
})->with([
    'maire' => ['mayor', 'maire', 'Arras'],
    'conseiller' => ['council', 'conseiller', 'Artois'],
]);

test('C15 : un poste déclaré attend tant que office_requested_at est posé ; une déclaration traitée n\'a pas de ligne', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $judge = CouncilOffice::where('key', 'juge')->value('id');
    $at = $now->copy()->subDays(2);

    jaaCouncil($map, jaaPlayer($map, 'Declarant'), ['pending_office_id' => $judge, 'office_requested_at' => $at]);
    // Déclaration traitée : office_requested_at est effacé, le poste visé n'est plus qu'un reste.
    jaaCouncil($map, jaaPlayer($map, 'Traite'), ['pending_office_id' => $judge, 'office_requested_at' => null]);

    $response = jaaGet($this, $admin);
    $event = jaaEvent($response, 'Poste déclaré : Declarant (Juge — Artois)');

    expect($event['date']->equalTo($at))->toBeTrue()
        ->and($event['domain'])->toBe('mandates')
        ->and(jaaCount($response, 'Poste déclaré'))->toBe(1)
        ->and(jaaTexts($response))->not->toContain('Poste déclaré : Traite (Juge — Artois)');
});

test('C15 : « pris » à started_at d\'une période commencée (jamais à venir), « quitté » à ended_at d\'une période terminée (jamais dans l\'avenir)', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $holder = jaaPlayer($map, 'Titulaire');
    // Mandat en cours : la fin des périodes ci-dessous n'est pas une « attente du successeur ».
    $mandate = jaaCouncil($map, $holder);

    // bailli : commencée il y a 10 jours, terminée à l'instant même (limite : « quitté » sort).
    jaaPeriod($mandate, 'bailli', $now->copy()->subDays(10), $now->copy());
    // juge : commencée il y a 5 jours, se termine dans une seconde : « pris » seulement.
    jaaPeriod($mandate, 'juge', $now->copy()->subDays(5), $now->copy()->addSecond());
    // procureur : commence dans une seconde, finit dans 20 jours : ni l'un ni l'autre.
    jaaPeriod($mandate, 'procureur', $now->copy()->addSecond(), $now->copy()->addDays(20));
    // connétable : commence à l'instant même (limite : « pris » sort), finit dans 20 jours.
    jaaPeriod($mandate, 'connetable', $now->copy(), $now->copy()->addDays(20));

    $response = jaaGet($this, $admin);
    $texts = jaaTexts($response);

    expect(jaaEvent($response, 'Poste pris : Titulaire (Bailli — Artois)')['date']->equalTo($now->copy()->subDays(10)))->toBeTrue()
        ->and(jaaEvent($response, 'Poste quitté : Titulaire (Bailli — Artois)')['date']->equalTo($now))->toBeTrue()
        ->and(jaaEvent($response, 'Poste pris : Titulaire (Juge — Artois)')['date']->equalTo($now->copy()->subDays(5)))->toBeTrue()
        ->and($texts)->not->toContain('Poste quitté : Titulaire (Juge — Artois)')
        ->and($texts)->not->toContain('Poste pris : Titulaire (Procureur — Artois)')
        ->and($texts)->not->toContain('Poste quitté : Titulaire (Procureur — Artois)')
        ->and(jaaEvent($response, 'Poste pris : Titulaire (Connétable — Artois)')['date']->equalTo($now))->toBeTrue()
        ->and($texts)->not->toContain('Poste quitté : Titulaire (Connétable — Artois)')
        ->and(jaaCount($response, 'Poste pris'))->toBe(3)
        ->and(jaaCount($response, 'Poste quitté'))->toBe(1);
});

// ─── D. Comptes ─────────────────────────────────────────────────────────────────────────────────

test('D16 : une adresse confirmée a sa ligne, datée de email_verified_at ; un compte sans adresse confirmée n\'a pas cette ligne', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $at = $now->copy()->subDays(3);

    User::factory()->create(['email' => 'confirme@example.test', 'created_at' => $now->copy()->subDays(100), 'email_verified_at' => $at]);
    User::factory()->unverified()->create(['email' => 'attente@example.test', 'created_at' => $now->copy()->subDays(2)]);
    // Confirmée il y a 31 jours : hors fenêtre.
    User::factory()->create(['email' => 'ancien@example.test', 'created_at' => $now->copy()->subDays(100), 'email_verified_at' => $now->copy()->subDays(31)]);

    $response = jaaGet($this, $admin);
    $texts = jaaTexts($response);
    $event = jaaEvent($response, 'Adresse confirmée : confirme@example.test');

    expect($event['date']->equalTo($at))->toBeTrue()
        ->and($event['domain'])->toBe('accounts')
        // Témoin : le compte non confirmé existe dans le journal, sans la ligne de confirmation.
        ->and($texts)->toContain('Nouveau compte : attente@example.test')
        ->and($texts)->not->toContain('Adresse confirmée : attente@example.test')
        ->and($texts)->not->toContain('Adresse confirmée : ancien@example.test');
});

// ─── E. Animation : rien de l'intérieur d'une activité ──────────────────────────────────────────

test('E17 : un coffre percé et un lot attribué ne font pas de ligne (ni nom de qui a percé ou reçu, ni nom du lot) ; création, lancement, tirage et clôture restent', function () {
    jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    activateRewardsType();

    // Décode le code : coffre créé, percé par une proposition juste, activité close.
    $decodeOwner = jaaPlayer($map, 'Organisateur');
    $decode = app(DecodeWorkflow::class);
    $activity = $decode->create($decodeOwner, AnimActivityType::where('key', 'decode')->firstOrFail(), [
        'name' => 'Coffre Interne', 'slug' => 'coffre-interne', 'province_id' => $map['provinceA']->id,
    ]);
    $secret = $decode->generateSecret($decodeOwner, $activity);
    app(DecodeProposals::class)->submit($decodeOwner, $activity, $secret, decodeSecretCode($secret->id), 'Perceur-Secret');
    $decode->close($decodeOwner, $activity->refresh());

    // Grille des lots : créée, remplie, tirée, un lot attribué, close.
    $gridOwner = mandatePlayer($map['cityA2'], ['pseudo' => 'Maitre']);
    $rewards = app(RewardsGridWorkflow::class);
    $grid = $rewards->create($gridOwner, AnimActivityType::where('key', 'rewards')->firstOrFail(), [
        'name' => 'Grille Interne', 'slug' => 'grille-interne', 'width' => 3, 'height' => 3, 'province_id' => $map['provinceA']->id,
    ]);
    $rewards->addLots($gridOwner, $grid, array_map(fn ($i) => "Epee-du-Destin-$i", range(1, 9)));
    $grid = $rewards->draw($gridOwner, $grid->refresh());
    $rewards->assign($gridOwner, $grid, $grid->lots()->first(), 'Receveur-Secret');
    $rewards->close($gridOwner, $grid->refresh());

    $events = [];
    $sql = jaaQueries(function () use (&$events) {
        $events = app(DashboardJournal::class)->read(DashboardJournal::ANIMATION)['events']->pluck('text')->all();
    });
    $all = implode("\n", $events);
    $response = jaaGet($this, $admin);

    expect($events)->toContain('Activité créée : « Coffre Interne » par Organisateur')
        ->and($events)->toContain('Activité lancée : « Coffre Interne » par Organisateur')
        ->and($events)->toContain('Activité clôturée : « Coffre Interne » par Organisateur')
        ->and($events)->toContain('Grille créée : « Grille Interne » par Maitre')
        ->and($events)->toContain('Grille tirée : « Grille Interne » par Maitre')
        ->and($events)->toContain('Grille clôturée : « Grille Interne » par Maitre')
        ->and($events)->toHaveCount(6)
        ->and($all)->not->toContain('Coffre percé')
        ->and($all)->not->toContain('Lot attribué')
        ->and($all)->not->toContain('Perceur-Secret')
        ->and($all)->not->toContain('Receveur-Secret')
        ->and($all)->not->toContain('Epee-du-Destin');
    foreach (['Coffre percé', 'Lot attribué', 'Perceur-Secret', 'Receveur-Secret', 'Epee-du-Destin'] as $hidden) {
        $response->assertDontSee($hidden);
    }
    foreach (['anim_decode_secrets', 'anim_decode_proposals', 'anim_rewards_lists'] as $table) {
        expect(array_values(array_filter($sql, fn (string $q) => str_contains($q, $table))))->toBe([], "le journal a lu $table");
    }
});

// ─── F. Personnage supprimé ─────────────────────────────────────────────────────────────────────

test('F18 : une colonne d\'auteur nulle donne « personnage supprimé » à la place du pseudo, et la ligne reste', function (Closure $make, string $pattern) {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();

    $make($map, jaaPlayer($map, 'Present'), $now->copy()->subDays(2), 0);
    $make($map, null, $now->copy()->subDays(3), 1);

    $texts = jaaTexts(jaaGet($this, $admin));

    expect(jaaMatches($texts, $pattern, 'Present'))->toBe(1)
        ->and(jaaMatches($texts, $pattern, 'personnage supprimé'))->toBe(1);
})->with(fn () => collect(jaaSources())
    ->filter(fn ($s, $name) => in_array($name, ['bilan de défense', 'entrée de liste', 'réglage des douaniers', 'inventaire de ville', 'relevé de mines'], true))
    ->map(fn ($s) => [$s['make'], $s['match']])
    ->all());

test('F18 : quand le personnage est réellement supprimé, la base coupe le lien et chaque ligne dit « personnage supprimé »', function () {
    $now = jaaFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $gone = jaaPlayer($map, 'Parti');
    $at = $now->copy()->subDays(2);

    CustomsReport::create([
        'city_id' => $map['cityA']->id, 'reported_on' => '2026-12-12', 'character_id' => $gone->id, 'author_role' => 'customs',
        'payload' => ['sections' => []], 'active' => true, 'created_at' => $at, 'updated_at' => $at,
    ]);
    CustomsWatchlistEntry::create([
        'province_id' => $map['provinceA']->id, 'colour' => CustomsWatchlistEntry::RED, 'added_on' => '2026-12-12',
        'payload' => ['pseudo' => 'x', 'reason' => 'y'], 'added_by_character_id' => $gone->id, 'created_at' => $at, 'updated_at' => $at,
    ]);
    ProvinceSecuritySettings::create([
        'province_id' => $map['provinceA']->id, 'customs_inactivity_days' => 100, 'updated_by_character_id' => $gone->id,
        'created_at' => $now->copy()->subDays(100), 'updated_at' => $at,
    ]);
    CityInventorySettings::create([
        'city_id' => $map['cityA']->id, 'data' => ['categories' => []], 'version' => 1, 'inventory' => 'x',
        'inventory_saved_at' => $at, 'updated_by_character_id' => $gone->id, 'created_at' => $at, 'updated_at' => $at,
    ]);
    MineReport::create([
        'province_id' => $map['provinceA']->id, 'reported_at' => '2026-12-12', 'character_id' => $gone->id, 'office_key' => 'commissaire_mines',
        'payload' => ['raw' => 'x'], 'active' => true, 'created_at' => $at, 'updated_at' => $at,
    ]);

    // Témoin : avant la suppression, c'est le pseudo.
    expect(jaaTexts(jaaGet($this, $admin)))->toContain('Bilan de défense saisi : Arras par Parti')
        ->and(jaaTexts(jaaGet($this, $admin)))->toContain('Inventaire enregistré : Arras par Parti');

    DB::table('characters')->where('id', $gone->id)->delete();

    $texts = jaaTexts(jaaGet($this, $admin));

    expect($texts)->toContain('Bilan de défense saisi : Arras par personnage supprimé')
        ->and($texts)->toContain('Entrée ajoutée à une liste : Artois par personnage supprimé')
        ->and($texts)->toContain('Réglage des douaniers modifié : Artois par personnage supprimé')
        ->and($texts)->toContain('Inventaire enregistré : Arras par personnage supprimé')
        ->and($texts)->toContain('Relevé mines : Artois par personnage supprimé')
        ->and(implode("\n", $texts))->not->toContain('par Parti');
});

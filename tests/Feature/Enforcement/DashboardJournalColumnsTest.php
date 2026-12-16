<?php

use App\Models\CityInventorySettings;
use App\Models\CustomsOfficer;
use App\Models\CustomsReport;
use App\Models\CustomsWatchlistEntry;
use App\Models\MineReport;
use App\Models\ProvinceSecuritySettings;
use App\Services\DashboardJournal;
use App\Support\CouncilWaiting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
| Le journal d'administration : QUI, OÙ, QUAND, JAMAIS LE CONTENU.
|
| La politique de confidentialité écrit (§6) : « pour mesurer l'utilisation du site, l'administrateur voit qui a fait une action avec un
| compte, où et quand, sans jamais en voir le contenu », et (§3) qu'aucune interface d'administration ne permet de consulter les inventaires,
| les listes ni les bilans, « restriction […] vérifiée automatiquement à chaque livraison ». Les tests `InventoryNotConsultableTest` et
| `SecurityNotConsultableTest` gardent les contrôleurs, les vues et les routes de l'administration ; ils ne regardent pas `App\Services`,
| où vit le journal. CE test est la vérification pour le journal : il écoute chaque requête qu'il envoie.
|
| Règle : dans une table de `DashboardJournal::COLUMNS` (tables sensibles ET tables liées : personnages, villes, provinces, postes), le
| journal ne lit QUE les colonnes listées (jamais `*`) ; il n'ouvre aucune table de
| `DashboardJournal::FORBIDDEN_TABLES`. Ajouter une colonne à `COLUMNS` est une décision sur ce que l'administrateur voit : elle se prend
| avec le texte de la politique, pas en passant.
*/

afterEach(fn () => Carbon::setTestNow());

/** Colonnes de CONTENU : aucune ne doit jamais entrer dans `COLUMNS`, quelle que soit la table. */
const JOURNAL_CONTENT_COLUMNS = [
    'payload', 'data', 'inventory', 'reserves', 'colour', 'note', 'decision_message', 'decision_reason', 'announcement_url', 'end_reason',
    'customs_inactivity_days', 'hourly_rate', 'species', 'combination', 'code', 'player', 'character_name', 'description',
    'closing_snapshot', 'password', 'password_hash', 'remember_token', 'pending_email', 'organizer_email', 'creator_ip_hash',
];

/**
 * Ce qu'une requête lit : la table et les colonnes de son `select`, ou null si ce n'est pas un `select … from <table>`.
 *
 * @return array{table: string, columns: list<string>}|null
 */
function journalSelect(string $sql): ?array
{
    if (preg_match('/^\s*select\s+(.*?)\s+from\s+["`]?(\w+)["`]?/is', $sql, $match) !== 1) {
        return null;
    }

    $columns = array_map(
        fn (string $column) => preg_replace('/^.*\./', '', str_replace(['"', '`'], '', trim($column))),
        explode(',', $match[1]),
    );

    return ['table' => $match[2], 'columns' => array_values($columns)];
}

/** @return list<string> ce que cette requête lit en trop, en clair ; vide si elle est permise */
function journalOffences(string $sql): array
{
    $select = journalSelect($sql);
    if ($select === null) {
        return [];
    }
    if (in_array($select['table'], DashboardJournal::FORBIDDEN_TABLES, true)) {
        return ["{$select['table']} : table interdite au journal"];
    }
    if (! isset(DashboardJournal::COLUMNS[$select['table']])) {
        return [];
    }

    $extra = array_diff($select['columns'], DashboardJournal::COLUMNS[$select['table']]);

    return array_values(array_map(fn (string $column) => "{$select['table']} : colonne « {$column} » lue", $extra));
}

/**
 * Lit le journal en écoutant ses requêtes. Celles de `CouncilWaiting` (l'attente du successeur, qui lit les dates des mandats pour dire
 * si un poste est encore tenu) ne sont pas celles du journal : rien de ce qu'elles lisent n'atteint une ligne.
 *
 * @return array{sql: list<string>, texts: list<string>}
 */
function journalRead(?string $domain = null): array
{
    $sql = [];
    DB::listen(function ($query) use (&$sql) {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === CouncilWaiting::class) {
                return;
            }
        }
        $sql[] = $query->sql;
    });

    $read = app(DashboardJournal::class)->read($domain);

    return ['sql' => $sql, 'texts' => $read['events']->pluck('text')->all()];
}

/** Une ligne dans chaque table sensible que le journal lit, avec un contenu reconnaissable. */
function journalSeedSensitive(): void
{
    $map = mandateMap();
    $now = Carbon::now();
    $guard = mandatePlayer($map['cityA'], ['pseudo' => 'Garde']);
    $chief = mandatePlayer($map['cityA'], ['pseudo' => 'Chef']);
    $mayor = mandatePlayer($map['cityA'], ['pseudo' => 'Maire']);

    approvedCouncil(mandatePlayer($map['cityA'], ['pseudo' => 'Bailli']), $map['provinceA'], '2026-12-01', '2026-12-02', 'bailli');
    approvedMayor($mayor, $map['cityA'], '2026-12-01');

    $newReport = CustomsReport::create([
        'city_id' => $map['cityA']->id, 'reported_on' => '2026-12-13', 'character_id' => $guard->id, 'author_role' => 'customs',
        'payload' => ['sections' => ['guet' => 'SECRET-BILAN']], 'active' => true,
    ]);
    CustomsReport::create([
        'city_id' => $map['cityA']->id, 'reported_on' => '2026-12-13', 'character_id' => $guard->id, 'author_role' => 'customs',
        'payload' => ['sections' => ['guet' => 'SECRET-ANCIEN-BILAN']], 'active' => null,
        'replaced_by_id' => $newReport->id, 'replaced_at' => $now, 'created_at' => $now->copy()->subHour(), 'updated_at' => $now,
    ]);
    CustomsWatchlistEntry::create([
        'province_id' => $map['provinceA']->id, 'colour' => CustomsWatchlistEntry::RED, 'added_on' => '2026-12-13',
        'payload' => ['pseudo' => 'SECRET-PSEUDO', 'reason' => 'SECRET-RAISON'], 'added_by_character_id' => $chief->id,
    ]);
    CustomsOfficer::create([
        'character_id' => $guard->id, 'province_id' => $map['provinceA']->id, 'city_id' => $map['cityA']->id,
        'status' => CustomsOfficer::REVOKED, 'active' => null, 'decided_by_character_id' => $chief->id, 'decision_level' => 1,
        'decided_at' => $now->copy()->subDays(2), 'in_office_from' => $now->copy()->subDays(2),
        'revoked_at' => $now->copy()->subDay(), 'revoked_by_character_id' => $chief->id, 'revocation_reason' => CustomsOfficer::REASON_PRIMARY,
    ]);
    ProvinceSecuritySettings::create(['province_id' => $map['provinceA']->id, 'customs_inactivity_days' => 77, 'updated_by_character_id' => $chief->id]);
    CityInventorySettings::create([
        'city_id' => $map['cityA']->id, 'data' => ['categories' => ['SECRET-REGLAGE']], 'version' => 1, 'inventory' => 'SECRET-INVENTAIRE',
        'inventory_saved_at' => $now, 'updated_by_character_id' => $mayor->id, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $newMines = MineReport::create([
        'province_id' => $map['provinceA']->id, 'reported_at' => '2026-12-13', 'character_id' => $chief->id, 'office_key' => 'bailli',
        'payload' => ['raw' => 'SECRET-MINES'], 'active' => true,
    ]);
    MineReport::create([
        'province_id' => $map['provinceA']->id, 'reported_at' => '2026-12-13', 'character_id' => $chief->id, 'office_key' => 'bailli',
        'payload' => ['raw' => 'SECRET-ANCIENNES-MINES'], 'active' => null, 'replaced_by_id' => $newMines->id, 'replaced_at' => $now,
        'created_at' => $now->copy()->subHour(), 'updated_at' => $now,
    ]);
}

test('aucune colonne de contenu ne figure parmi les colonnes permises au journal, et aucune table interdite n\'y est listée', function () {
    foreach (DashboardJournal::COLUMNS as $table => $columns) {
        expect(array_values(array_intersect($columns, JOURNAL_CONTENT_COLUMNS)))->toBe([], "colonne de contenu permise dans $table")
            ->and(array_values(preg_grep('/^price_/', $columns)))->toBe([], "montant d'un prix permis dans $table");
    }

    expect(array_intersect(array_keys(DashboardJournal::COLUMNS), DashboardJournal::FORBIDDEN_TABLES))->toBe([]);
});

test('contrôle positif : le détecteur voit un `*`, une colonne de contenu et une table interdite, et laisse passer une lecture permise', function () {
    expect(journalOffences('select * from "customs_reports" where "created_at" >= ?'))->toBe(['customs_reports : colonne « * » lue'])
        ->and(journalOffences('select "id", "payload" from "customs_reports"'))->toBe(['customs_reports : colonne « payload » lue'])
        ->and(journalOffences('select `id`, `colour` from `customs_watchlist_entries`'))->toBe(['customs_watchlist_entries : colonne « colour » lue'])
        ->and(journalOffences('select "customs_reports"."payload" from "customs_reports"'))->toBe(['customs_reports : colonne « payload » lue'])
        ->and(journalOffences('select "id" from "anim_rewards_lists"'))->toBe(['anim_rewards_lists : table interdite au journal'])
        ->and(journalOffences('select "id" from "character_inventory_settings"'))->toBe(['character_inventory_settings : table interdite au journal'])
        ->and(journalOffences('select "id" from "province_inventory_reserves"'))->toBe(['province_inventory_reserves : table interdite au journal'])
        ->and(journalOffences('select "id", "reserves" from "province_inventory_snapshots"'))->toBe(['province_inventory_snapshots : colonne « reserves » lue'])
        ->and(journalOffences('select "id", "city_id", "character_id", "created_at", "replaced_by_id" from "customs_reports"'))->toBe([])
        // Une table liée lue en entier (auteur, lieu, poste) est vue aussi : le journal n'en tire que le pseudo ou le nom.
        ->and(journalOffences('select * from "characters" where "characters"."id" in (1)'))->toBe(['characters : colonne « * » lue'])
        ->and(journalOffences('select "id", "pseudo", "user_id" from "characters" where "id" in (1)'))->toBe(['characters : colonne « user_id » lue'])
        ->and(journalOffences('select "id", "city_name", "province_id" from "rk_cities" where "rk_cities"."id" in (1)'))->toBe([])
        ->and(journalOffences('select * from "rk_provinces" where "rk_provinces"."id" in (1)'))->toBe(['rk_provinces : colonne « * » lue'])
        // Une table hors de la liste n'est pas jugée.
        ->and(journalOffences('select * from "roles" where "id" in (1)'))->toBe([]);
});

test('le journal ne lit, dans chaque table sensible, que les colonnes permises, et n\'ouvre aucune table interdite', function (?string $domain) {
    Carbon::setTestNow(Carbon::parse('2026-12-14 12:00:00', 'UTC'));
    journalSeedSensitive();

    $read = journalRead($domain);

    $offences = [];
    $tables = [];
    foreach ($read['sql'] as $sql) {
        $offences = [...$offences, ...journalOffences($sql)];
        $tables[] = journalSelect($sql)['table'] ?? null;
    }

    expect(array_values(array_unique($offences)))->toBe([]);

    // La lecture a bien eu lieu : sans cela, « aucune colonne en trop » ne prouverait rien.
    if ($domain === null) {
        foreach (array_keys(DashboardJournal::COLUMNS) as $table) {
            expect($tables)->toContain($table);
        }
    }
})->with(['tout' => [null], ...array_map(fn (string $domain) => [$domain], array_combine(DashboardJournal::domains(), DashboardJournal::domains()))]);

test('peu de requêtes : une table à plusieurs événements est lue une fois, et les tables liées une fois pour tout le journal', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-14 12:00:00', 'UTC'));
    journalSeedSensitive();

    $reads = array_count_values(array_filter(array_map(fn (string $sql) => journalSelect($sql)['table'] ?? null, journalRead()['sql'])));

    // Un retour à une lecture par événement (ou par relation) ferait monter ces nombres.
    expect($reads['mayor_mandates'])->toBe(1)
        ->and($reads['customs_officers'])->toBe(1)
        ->and($reads['council_office_periods'])->toBe(1)
        // Les mandats du conseil : la source des mandats, puis les mandats des périodes de poste.
        ->and($reads['council_mandates'])->toBe(2)
        ->and($reads['rk_cities'])->toBe(1)
        ->and($reads['rk_provinces'])->toBe(1)
        ->and($reads['council_offices'])->toBe(1)
        // Les personnages : la source « personnage créé », puis les auteurs de tout le journal.
        ->and($reads['characters'])->toBe(2);
});

test('les lignes de la Salle des gardes et des stocks disent le fait, le lieu et l\'auteur ; aucun contenu, aucune couleur de liste', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-14 12:00:00', 'UTC'));
    journalSeedSensitive();

    $texts = journalRead()['texts'];
    // Les lignes des comptes portent une adresse tirée au hasard par la fabrique (elle peut contenir « 77 » ou « red ») : elles ne
    // disent rien du contenu, et sont écartées de la recherche pour que ce test ne rougisse jamais par hasard.
    $all = implode("\n", array_filter($texts, fn (string $text) => ! str_contains($text, '@')));

    expect($texts)->toContain('Bilan de défense saisi : Arras par Garde')
        ->and($texts)->toContain('Bilan de défense complété ou corrigé : Arras par Garde')
        ->and($texts)->toContain('Entrée ajoutée à une liste : Artois par Chef')
        ->and($texts)->toContain('Douanier révoqué : Garde (Arras) par Chef')
        ->and($texts)->toContain('Réglage des douaniers modifié : Artois par Chef')
        ->and($texts)->toContain('Inventaire enregistré : Arras par Maire')
        ->and($texts)->toContain('Relevé mines remplacé : Artois par Chef');

    expect($all)->not->toContain('SECRET')
        ->and($all)->not->toMatch('/rouge|verte|\bred\b|\bgreen\b/i')
        ->and($all)->not->toContain('77');
});

test('un douanier validé ou révoqué par un personnage supprimé depuis garde sa ligne, signée « personnage supprimé »', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-14 12:00:00', 'UTC'));
    $map = mandateMap();
    $now = Carbon::now();
    $guard = mandatePlayer($map['cityA'], ['pseudo' => 'Garde']);
    $chief = mandatePlayer($map['cityA'], ['pseudo' => 'Chef']);

    $officer = CustomsOfficer::create([
        'character_id' => $guard->id, 'province_id' => $map['provinceA']->id, 'city_id' => $map['cityA']->id,
        'status' => CustomsOfficer::REVOKED, 'active' => null, 'decided_by_character_id' => $chief->id, 'decision_level' => 1,
        'decided_at' => $now->copy()->subDays(2), 'in_office_from' => $now->copy()->subDays(2),
        'revoked_at' => $now->copy()->subDay(), 'revoked_by_character_id' => $chief->id, 'revocation_reason' => CustomsOfficer::REASON_PRIMARY,
    ]);

    // Témoin : tant que le personnage existe, les deux lignes le nomment.
    expect(journalRead('security')['texts'])
        ->toContain('Douanier validé : Garde (Arras) par Chef')
        ->toContain('Douanier révoqué : Garde (Arras) par Chef');

    // La base coupe le lien à la suppression du personnage (`nullOnDelete`) : c'est cet état que le journal relit.
    $officer->forceFill(['decided_by_character_id' => null, 'revoked_by_character_id' => null])->save();

    expect(journalRead('security')['texts'])
        ->toContain('Douanier validé : Garde (Arras) par personnage supprimé')
        ->toContain('Douanier révoqué : Garde (Arras) par personnage supprimé');
});

test('la page du tableau de bord ne laisse sortir aucun contenu des tables sensibles', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-14 12:00:00', 'UTC'));
    journalSeedSensitive();

    $response = $this->actingAs(mandateAdmin())->get('/dashboard')->assertOk();

    $response->assertSee('Bilan de défense saisi : Arras par Garde');
    foreach (['SECRET-BILAN', 'SECRET-ANCIEN-BILAN', 'SECRET-PSEUDO', 'SECRET-RAISON', 'SECRET-INVENTAIRE', 'SECRET-REGLAGE', 'SECRET-MINES'] as $secret) {
        $response->assertDontSee($secret);
    }
});

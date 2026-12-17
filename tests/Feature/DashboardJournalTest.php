<?php

use App\Models\AnimActivityType;
use App\Models\Character;
use App\Models\CityInventorySnapshot;
use App\Models\CustomsOfficer;
use App\Models\FinanceReport;
use App\Models\LivestockBirth;
use App\Models\Province;
use App\Models\ProvinceFeedPrice;
use App\Models\ProvinceInventorySnapshot;
use App\Models\User;
use App\Services\DashboardJournal;
use App\Services\DecodeWorkflow;
use App\Services\RewardsGridWorkflow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
| Journal du tableau de bord (« Activité récente ») : fenêtre de 30 jours, sources d'Économie ajoutées, filtre par domaine,
| regroupement par jour de Paris, badge et clôture sans tirage d'Animation. Les tests voisins (sources de base, tri) sont dans
| DashboardSpecificTest.php.
|
| L'horloge est figée en UTC (pas en heure de Paris) : la borne des 30 jours est comparée à des dates stockées en UTC.
*/

afterEach(fn () => Carbon::setTestNow());

// ─── Aides ──────────────────────────────────────────────────────────────────────────────────────

/** Fige l'horloge à une heure UTC et rend « maintenant » (UTC). */
function jrFreeze(string $utc = '2026-12-14 12:00:00'): Carbon
{
    Carbon::setTestNow(Carbon::parse($utc, 'UTC'));

    return Carbon::now();
}

/** Affiche le tableau de bord ($query : « ?domain=… »). */
function jrGet($test, User $admin, string $query = '')
{
    return $test->actingAs($admin)->get('/dashboard'.$query)->assertOk();
}

/** Les textes des événements du journal tel que la vue le reçoit. @return list<string> */
function jrTexts($response): array
{
    return $response->viewData('recentActivity')->pluck('text')->all();
}

/** L'événement dont le texte est exactement $text, ou échec explicite. */
function jrEvent($response, string $text): array
{
    $event = $response->viewData('recentActivity')->firstWhere('text', $text);
    expect($event)->not->toBeNull("aucun événement du journal ne dit « $text »");

    return $event;
}

/** Combien d'événements dont le texte commence par $prefix. */
function jrCount($response, string $prefix): int
{
    return $response->viewData('recentActivity')->filter(fn ($e) => str_starts_with($e['text'], $prefix))->count();
}

/**
 * Une ligne de chaque source d'Économie ajoutée, posée à l'instant $at (la date qui fait l'événement). Les autres dates de la
 * ligne sont volontairement hors de la fenêtre : si le journal se trompait de colonne, la ligne disparaîtrait.
 *
 * @return array<string, array{0: Closure, 1: string}> nom → [création, début du texte]
 */
function jrEconomySources(): array
{
    return [
        'stocks de province' => [
            fn (array $map, ?Character $author, Carbon $at, int $i) => ProvinceInventorySnapshot::create([
                'province_id' => $map['provinceA']->id, 'taken_on' => Carbon::parse('2026-01-01')->addDays($i)->toDateString(),
                'character_id' => $author?->id, 'office_key' => 'commissaire_commerce', 'payload' => 'texte collé '.$i,
                'created_at' => $at, 'updated_at' => $at,
            ]),
            'Stocks inscrits : Artois par ',
        ],
        'stocks de ville' => [
            fn (array $map, ?Character $author, Carbon $at, int $i) => CityInventorySnapshot::create([
                'city_id' => $map['cityA']->id, 'taken_on' => Carbon::parse('2026-01-01')->addDays($i)->toDateString(),
                'character_id' => $author?->id, 'office_key' => 'mayor', 'payload' => 'texte collé '.$i,
                'created_at' => $at, 'updated_at' => $at,
            ]),
            'Stocks inscrits : Arras par ',
        ],
        'naissances déclarées' => [
            fn (array $map, ?Character $author, Carbon $at, int $i) => LivestockBirth::create([
                'province_id' => $map['provinceA']->id, 'born_on' => '2026-01-01', 'character_id' => $author?->id,
                'payload' => ['species' => 'cow'], 'created_at' => $at, 'updated_at' => $at,
            ]),
            'Naissance déclarée : Artois par ',
        ],
        'naissances retirées' => [
            fn (array $map, ?Character $author, Carbon $at, int $i) => LivestockBirth::create([
                'province_id' => $map['provinceA']->id, 'born_on' => '2026-01-01', 'character_id' => null,
                'payload' => ['species' => 'cow'], 'created_at' => Carbon::now()->subDays(100), 'updated_at' => $at,
                'withdrawn_at' => $at, 'withdrawn_by_character_id' => $author?->id,
            ]),
            'Naissance retirée : Artois par ',
        ],
        'bilans financiers inscrits' => [
            fn (array $map, ?Character $author, Carbon $at, int $i) => FinanceReport::create([
                'province_id' => $map['provinceA']->id, 'reported_on' => Carbon::parse('2026-01-01')->addDays($i)->toDateString(),
                'character_id' => $author?->id, 'payload' => ['treasury' => $i], 'created_at' => $at, 'updated_at' => $at,
            ]),
            'Bilan financier inscrit : Artois par ',
        ],
        'prix du bétail enregistrés' => [
            fn (array $map, ?Character $author, Carbon $at, int $i) => ProvinceFeedPrice::create([
                'province_id' => $map['provinceA']->id, 'effective_from' => Carbon::parse('2026-01-01')->addDays($i)->toDateString(),
                'price_wheat' => 12, 'created_by_character_id' => $author?->id, 'created_at' => $at, 'updated_at' => $at,
            ]),
            'Prix du bétail enregistrés : Artois par ',
        ],
        'prix du bétail modifiés' => [
            fn (array $map, ?Character $author, Carbon $at, int $i) => ProvinceFeedPrice::create([
                'province_id' => $map['provinceA']->id, 'effective_from' => Carbon::parse('2026-01-01')->addDays($i)->toDateString(),
                'price_wheat' => 12, 'created_by_character_id' => null, 'updated_by_character_id' => $author?->id,
                'created_at' => Carbon::now()->subDays(100), 'updated_at' => $at,
            ]),
            'Prix du bétail modifiés : Artois par ',
        ],
    ];
}

/**
 * Insère $count lignes d'une source, directement en base, à la minute (index + 1) avant maintenant : la ligne d'index 0 est la plus
 * récente. $letter : « A » (Artois / Arras) ou « B » (Berry / Bourges).
 */
function jrBulk(string $kind, array $map, Character $author, int $count, int $start, string $letter): void
{
    $rows = [];
    for ($i = $start; $i < $start + $count; $i++) {
        $at = Carbon::now()->subMinutes($i + 1)->format('Y-m-d H:i:s');
        $old = Carbon::now()->subDays(100)->format('Y-m-d H:i:s');
        $province = $map['province'.$letter]->id;
        $city = $map['city'.$letter]->id;

        $rows[] = match ($kind) {
            'births' => ['livestock_births', ['province_id' => $province, 'born_on' => '2026-01-01', 'character_id' => $author->id, 'payload' => 'x', 'created_at' => $at, 'updated_at' => $at]],
            'withdrawn' => ['livestock_births', ['province_id' => $province, 'born_on' => '2026-01-01', 'character_id' => null, 'payload' => 'x', 'created_at' => $old, 'updated_at' => $at, 'withdrawn_at' => $at, 'withdrawn_by_character_id' => $author->id]],
            'province_stocks' => ['province_inventory_snapshots', ['province_id' => $province, 'taken_on' => '2026-01-01', 'character_id' => $author->id, 'office_key' => 'commissaire_commerce', 'payload' => 'x', 'active' => null, 'created_at' => $at, 'updated_at' => $at]],
            'city_stocks' => ['city_inventory_snapshots', ['city_id' => $city, 'taken_on' => '2026-01-01', 'character_id' => $author->id, 'office_key' => 'mayor', 'payload' => 'x', 'active' => null, 'created_at' => $at, 'updated_at' => $at]],
            'feed_prices' => ['province_feed_prices', ['province_id' => $province, 'effective_from' => Carbon::parse('2000-01-01')->addDays($i)->toDateString(), 'created_by_character_id' => $author->id, 'created_at' => $at, 'updated_at' => $at]],
            'feed_changes' => ['province_feed_prices', ['province_id' => $province, 'effective_from' => Carbon::parse('2000-01-01')->addDays($i)->toDateString(), 'updated_by_character_id' => $author->id, 'created_at' => $old, 'updated_at' => $at]],
        };
    }

    foreach (collect($rows)->groupBy(0) as $table => $group) {
        foreach ($group->pluck(1)->chunk(50) as $chunk) {
            DB::table($table)->insert($chunk->all());
        }
    }
}

/** Un événement dans chacun des quatre domaines : compte (l'administrateur), mandat, naissance, activité de Décode le code. */
function jrSeedAllDomains(array $map): void
{
    $player = mandatePlayer($map['cityA'], ['pseudo' => 'Joueur']);
    approvedMayor($player, $map['cityA'], '2026-12-10');
    LivestockBirth::create(['province_id' => $map['provinceA']->id, 'born_on' => '2026-12-12', 'character_id' => $player->id, 'payload' => ['species' => 'cow']]);
    app(DecodeWorkflow::class)->create(
        mandatePlayer($map['cityA2'], ['pseudo' => 'Organisateur']),
        AnimActivityType::where('key', 'decode')->firstOrFail(),
        ['name' => 'Coffre Domaine', 'slug' => 'coffre-domaine', 'province_id' => $map['provinceA']->id],
    );
}

// ─── A. Fenêtre de 30 jours ─────────────────────────────────────────────────────────────────────

test('chaque source d\'Économie ajoutée ne montre que les 30 derniers jours (29 jours oui, 31 jours non, bornes à la minute)', function (Closure $make, string $prefix) {
    $now = jrFreeze();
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
        $make($map, mandatePlayer($map['cityA'], ['pseudo' => $pseudo]), $at, $i++);
    }

    $texts = jrTexts(jrGet($this, $admin));

    expect($texts)->toContain($prefix.'Dedans29')
        ->and($texts)->toContain($prefix.'DedansBorne')
        ->and($texts)->not->toContain($prefix.'HorsBorne')
        ->and($texts)->not->toContain($prefix.'Hors31');
})->with(fn () => collect(jrEconomySources())->map(fn ($s) => [$s[0], $s[1]])->all());

test('une source qui dépasse 300 lignes dans la fenêtre est nommée « Journal incomplet » et garde les 300 plus récentes ; à 300 elle ne l\'est pas', function (string $kind, string $key, string $label, string $recent, string $oldPlace) {
    jrFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $author = mandatePlayer($map['cityA'], ['pseudo' => 'Scribe']);

    // 300 lignes : exactement la limite, rien n'est tronqué.
    jrBulk($kind, $map, $author, DashboardJournal::SOURCE_LIMIT, 0, 'A');
    $response = jrGet($this, $admin);
    expect($response->viewData('journalTruncated'))->not->toContain($key)
        ->and(jrCount($response, $recent))->toBe(300);
    $response->assertDontSee('Journal incomplet');

    // Une 301e, plus ancienne, dans le lieu B : la source est tronquée et c'est elle, la plus ancienne, qui disparaît.
    jrBulk($kind, $map, $author, 1, 300, 'B');
    $response = jrGet($this, $admin);
    expect($response->viewData('journalTruncated'))->toContain($key)
        ->and(jrCount($response, $recent))->toBe(300)
        ->and(implode("\n", jrTexts($response)))->not->toContain($oldPlace);
    $response->assertSee('Journal incomplet : plus de 300 lignes pour « '.$label.' » en 30 jours', false);
})->with([
    'naissances déclarées' => ['births', 'births', 'Naissances déclarées', 'Naissance déclarée : Artois par Scribe', 'Berry'],
    'naissances retirées' => ['withdrawn', 'withdrawn_births', 'Naissances retirées', 'Naissance retirée : Artois par Scribe', 'Berry'],
    'stocks de province' => ['province_stocks', 'stock_snapshots', 'Stocks inscrits', 'Stocks inscrits : Artois par Scribe', 'Berry'],
    'stocks de ville' => ['city_stocks', 'stock_snapshots', 'Stocks inscrits', 'Stocks inscrits : Arras par Scribe', 'Bourges'],
    'prix du bétail enregistrés' => ['feed_prices', 'feed_prices', 'Prix du bétail enregistrés', 'Prix du bétail enregistrés : Artois par Scribe', 'Berry'],
    'prix du bétail modifiés' => ['feed_changes', 'feed_price_changes', 'Prix du bétail modifiés', 'Prix du bétail modifiés : Artois par Scribe', 'Berry'],
]);

test('une table lue une seule fois (douaniers) garde la même limite : à 300 lignes rien n\'est tronqué, à 301 la plus anciennement créée disparaît', function () {
    jrFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $author = mandatePlayer($map['cityA'], ['pseudo' => 'Scribe']);
    $row = fn (string $city, string $at) => [
        'character_id' => $author->id, 'province_id' => $map['provinceA']->id, 'city_id' => $map[$city]->id,
        'status' => CustomsOfficer::REJECTED, 'active' => null, 'created_at' => $at, 'updated_at' => $at,
    ];

    // La plus anciennement créée (lieu B), d'abord hors de la fenêtre ; puis 300 demandes dans la fenêtre (lieu A).
    $oldest = DB::table('customs_officers')->insertGetId($row('cityB', Carbon::now()->subDays(40)->format('Y-m-d H:i:s')));
    foreach (collect(range(1, DashboardJournal::SOURCE_LIMIT))->chunk(50) as $chunk) {
        DB::table('customs_officers')->insert($chunk->map(fn (int $i) => $row('cityA', Carbon::now()->subMinutes($i)->format('Y-m-d H:i:s')))->all());
    }

    $response = jrGet($this, $admin);
    expect($response->viewData('journalTruncated'))->not->toContain('customs_officers')
        ->and(jrCount($response, 'Demande de douanier : Arras par Scribe'))->toBe(300);
    $response->assertDontSee('Journal incomplet');

    // Elle entre dans la fenêtre : 301 lignes, la table est tronquée et c'est elle qui disparaît.
    DB::table('customs_officers')->where('id', $oldest)->update(['created_at' => Carbon::now()->subDays(2)->format('Y-m-d H:i:s')]);

    $response = jrGet($this, $admin);
    expect($response->viewData('journalTruncated'))->toContain('customs_officers')
        ->and(jrCount($response, 'Demande de douanier : Arras par Scribe'))->toBe(300)
        ->and(implode("\n", jrTexts($response)))->not->toContain('Bourges');
    $response->assertSee('Journal incomplet : plus de 300 lignes pour « Douaniers » en 30 jours', false);
});

test('les mandats et les périodes de poste, lus une fois par table, gardent la limite : à 300 rien n\'est tronqué, à 301 le bandeau nomme la table et la plus anciennement créée disparaît', function (string $kind, string $key, string $label, string $recent, string $oldPlace) {
    jrFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $author = mandatePlayer($map['cityA'], ['pseudo' => 'Scribe']);
    $stamp = fn (Carbon $at) => $at->format('Y-m-d H:i:s');
    $far = $stamp(Carbon::now()->subDays(40));
    $mandate = fn (string $letter, string $at) => [
        'character_id' => $author->id, 'status' => 'rejected', 'declared_started_at' => '2026-01-01', 'started_at' => '2026-01-01',
        'announcement_url' => 'https://exemple.test/annonce', 'created_at' => $at, 'updated_at' => $at,
    ] + ($kind === 'mayor' ? ['city_id' => $map['city'.$letter]->id] : ['province_id' => $map['province'.$letter]->id]);

    if ($kind === 'periods') {
        // Deux mandats du conseil hors de la fenêtre (aucune ligne de mandat) : seules leurs périodes de poste parlent.
        $office = DB::table('council_offices')->where('key', 'bailli')->value('id');
        $mandates = ['A' => DB::table('council_mandates')->insertGetId($mandate('A', $far)), 'B' => DB::table('council_mandates')->insertGetId($mandate('B', $far))];
        $table = 'council_office_periods';
        $column = 'started_at';
        $row = fn (string $letter, string $at) => [
            'council_mandate_id' => $mandates[$letter], 'council_office_id' => $office, 'started_at' => $at,
            'ended_at' => $stamp(Carbon::now()->addDays(60)), 'end_reason' => 'x', 'created_at' => $at, 'updated_at' => $at,
        ];
    } else {
        $table = $kind === 'mayor' ? 'mayor_mandates' : 'council_mandates';
        $column = 'created_at';
        $row = $mandate;
    }

    // La plus anciennement créée (lieu B), d'abord hors de la fenêtre ; puis 300 lignes dans la fenêtre (lieu A).
    $oldest = DB::table($table)->insertGetId($row('B', $far));
    foreach (collect(range(1, DashboardJournal::SOURCE_LIMIT))->chunk(50) as $chunk) {
        DB::table($table)->insert($chunk->map(fn (int $i) => $row('A', $stamp(Carbon::now()->subMinutes($i))))->all());
    }

    $response = jrGet($this, $admin);
    expect($response->viewData('journalTruncated'))->not->toContain($key)
        ->and(jrCount($response, $recent))->toBe(300);
    $response->assertDontSee('Journal incomplet');

    // Elle entre dans la fenêtre : 301 lignes, la table est tronquée et c'est elle qui disparaît.
    DB::table($table)->where('id', $oldest)->update([$column => $stamp(Carbon::now()->subDays(2))]);

    $response = jrGet($this, $admin);
    expect($response->viewData('journalTruncated'))->toContain($key)
        ->and(jrCount($response, $recent))->toBe(300)
        ->and(implode("\n", jrTexts($response)))->not->toContain($oldPlace);
    $response->assertSee('Journal incomplet : plus de 300 lignes pour « '.$label.' » en 30 jours', false);
})->with([
    'mandats de maire' => ['mayor', 'mandates', 'Mandats', 'Demande de mandat : Scribe (maire — Arras)', 'Bourges'],
    'mandats du conseil' => ['council', 'mandates', 'Mandats', 'Demande de mandat : Scribe (conseiller — Artois)', 'Berry'],
    'périodes de poste' => ['periods', 'office_periods', 'Postes du conseil', 'Poste pris : Scribe (Bailli — Artois)', 'Berry'],
]);

// ─── B. Sources d'Économie ──────────────────────────────────────────────────────────────────────

test('une inscription au Registre des stocks est datée de sa création, jamais du jour visé, sans lien, dans le domaine Économie', function (string $model, string $placeKey, string $place, string $office) {
    $now = jrFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $author = mandatePlayer($map['cityA'], ['pseudo' => 'Registraire']);
    $created = $now->copy()->subDays(3)->setTime(10, 15);

    // `taken_on` est un mois avant la fenêtre : si le journal datait de ce jour-là, la ligne n'y serait pas.
    $model::create([
        str_contains($model, 'City') ? 'city_id' : 'province_id' => $map[$placeKey]->id, 'taken_on' => '2026-10-01',
        'character_id' => $author->id, 'office_key' => $office, 'payload' => 'texte collé', 'created_at' => $created, 'updated_at' => $created,
    ]);

    $event = jrEvent(jrGet($this, $admin), "Stocks inscrits : $place par Registraire");

    expect($event['date']->equalTo($created))->toBeTrue()
        ->and($event['domain'])->toBe('economy')
        ->and($event['url'])->toBeNull();
})->with([
    'province' => [ProvinceInventorySnapshot::class, 'provinceA', 'Artois', 'commissaire_commerce'],
    'ville' => [CityInventorySnapshot::class, 'cityA', 'Arras', 'mayor'],
]);

test('une inscription qui en remplace une autre fait deux lignes : l\'ancienne « inscrits », la nouvelle « remplacés », chacune avec son auteur et sa date', function (string $model, string $placeColumn, string $placeKey, string $place, string $office) {
    $now = jrFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $oldAuthor = mandatePlayer($map['cityA'], ['pseudo' => 'Ancien']);
    $newAuthor = mandatePlayer($map['cityA'], ['pseudo' => 'Nouveau']);
    $oldAt = $now->copy()->subDays(2);
    $newAt = $now->copy()->subDay();

    $new = $model::create([
        $placeColumn => $map[$placeKey]->id, 'taken_on' => '2026-12-13', 'character_id' => $newAuthor->id, 'office_key' => $office,
        'payload' => 'nouveau texte', 'created_at' => $newAt, 'updated_at' => $newAt,
    ]);
    $model::create([
        $placeColumn => $map[$placeKey]->id, 'taken_on' => '2026-12-13', 'character_id' => $oldAuthor->id, 'office_key' => $office,
        'payload' => 'ancien texte', 'active' => null, 'replaced_by_id' => $new->id, 'replaced_at' => $newAt,
        'created_at' => $oldAt, 'updated_at' => $oldAt,
    ]);

    $response = jrGet($this, $admin);
    $texts = jrTexts($response);

    expect(jrEvent($response, "Stocks inscrits : $place par Ancien")['date']->equalTo($oldAt))->toBeTrue()
        ->and(jrEvent($response, "Stocks remplacés : $place par Nouveau")['date']->equalTo($newAt))->toBeTrue()
        ->and($texts)->not->toContain("Stocks inscrits : $place par Nouveau")
        ->and($texts)->not->toContain("Stocks remplacés : $place par Ancien")
        ->and(jrCount($response, 'Stocks '))->toBe(2);
})->with([
    'province' => [ProvinceInventorySnapshot::class, 'province_id', 'provinceA', 'Artois', 'commissaire_commerce'],
    'ville' => [CityInventorySnapshot::class, 'city_id', 'cityA', 'Arras', 'mayor'],
]);

test('une naissance déclarée est datée de sa création et signée de son auteur ; une naissance retirée garde sa ligne « déclarée » et a la sienne, datée du retrait', function () {
    $now = jrFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $declarant = mandatePlayer($map['cityA'], ['pseudo' => 'Declarant']);
    $author = mandatePlayer($map['cityA'], ['pseudo' => 'Auteur']);
    $remover = mandatePlayer($map['cityA'], ['pseudo' => 'Retireur']);

    // Une naissance restée en place (Artois), une retirée (Berry).
    LivestockBirth::create([
        'province_id' => $map['provinceA']->id, 'born_on' => '2026-12-01', 'character_id' => $declarant->id,
        'payload' => ['species' => 'cow'], 'created_at' => $now->copy()->subDays(4), 'updated_at' => $now->copy()->subDays(4),
    ]);
    LivestockBirth::create([
        'province_id' => $map['provinceB']->id, 'born_on' => '2026-12-01', 'character_id' => $author->id,
        'payload' => ['species' => 'sheep'], 'created_at' => $now->copy()->subDays(6), 'updated_at' => $now->copy()->subDays(2),
        'withdrawn_at' => $now->copy()->subDays(2), 'withdrawn_by_character_id' => $remover->id,
    ]);

    $response = jrGet($this, $admin);

    $kept = jrEvent($response, 'Naissance déclarée : Artois par Declarant');
    $declared = jrEvent($response, 'Naissance déclarée : Berry par Auteur');
    $withdrawn = jrEvent($response, 'Naissance retirée : Berry par Retireur');

    expect($kept['date']->equalTo($now->copy()->subDays(4)))->toBeTrue()
        ->and($declared['date']->equalTo($now->copy()->subDays(6)))->toBeTrue()
        ->and($withdrawn['date']->equalTo($now->copy()->subDays(2)))->toBeTrue()
        ->and([$kept['domain'], $declared['domain'], $withdrawn['domain']])->each->toBe('economy')
        ->and([$kept['url'], $declared['url'], $withdrawn['url']])->each->toBeNull()
        // La naissance non retirée n'a pas de ligne « retirée », la retirée n'en a qu'une.
        ->and(jrCount($response, 'Naissance retirée'))->toBe(1)
        ->and(jrTexts($response))->not->toContain('Naissance retirée : Artois par Declarant');
});

test('les prix du bétail : « enregistrés » à la création, « modifiés » seulement si updated_at est strictement postérieur à created_at', function () {
    $now = jrFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $maine = Province::factory()->create(['province_name' => 'Maine']);
    $creator = mandatePlayer($map['cityA'], ['pseudo' => 'Createur']);
    $fixer = mandatePlayer($map['cityA'], ['pseudo' => 'Correcteur']);
    $createdAt = $now->copy()->subDays(5);

    // Artois : créé et jamais corrigé (updated_at = created_at, même si un correcteur est inscrit) → une seule ligne.
    ProvinceFeedPrice::create([
        'province_id' => $map['provinceA']->id, 'effective_from' => '2026-12-01', 'price_wheat' => 10,
        'created_by_character_id' => $creator->id, 'updated_by_character_id' => $fixer->id, 'created_at' => $createdAt, 'updated_at' => $createdAt,
    ]);
    // Berry : corrigé deux jours avant maintenant → deux lignes, chacune avec son auteur et sa date.
    ProvinceFeedPrice::create([
        'province_id' => $map['provinceB']->id, 'effective_from' => '2026-12-01', 'price_wheat' => 10,
        'created_by_character_id' => $creator->id, 'updated_by_character_id' => $fixer->id, 'created_at' => $createdAt, 'updated_at' => $now->copy()->subDays(2),
    ]);
    // Maine : une seconde d'écart suffit.
    ProvinceFeedPrice::create([
        'province_id' => $maine->id, 'effective_from' => '2026-12-01', 'price_wheat' => 10,
        'created_by_character_id' => $creator->id, 'updated_by_character_id' => $fixer->id, 'created_at' => $createdAt, 'updated_at' => $createdAt->copy()->addSecond(),
    ]);

    $response = jrGet($this, $admin);
    $texts = jrTexts($response);

    $recorded = jrEvent($response, 'Prix du bétail enregistrés : Berry par Createur');
    $changed = jrEvent($response, 'Prix du bétail modifiés : Berry par Correcteur');

    expect($recorded['date']->equalTo($createdAt))->toBeTrue()
        ->and($changed['date']->equalTo($now->copy()->subDays(2)))->toBeTrue()
        ->and([$recorded['domain'], $changed['domain']])->each->toBe('economy')
        ->and([$recorded['url'], $changed['url']])->each->toBeNull()
        ->and($texts)->toContain('Prix du bétail enregistrés : Artois par Createur')
        ->and($texts)->not->toContain('Prix du bétail modifiés : Artois par Correcteur')
        ->and($texts)->toContain('Prix du bétail modifiés : Maine par Correcteur')
        ->and(jrCount($response, 'Prix du bétail modifiés'))->toBe(2);
});

test('un auteur disparu (colonne nulle) donne « personnage supprimé » à la place du pseudo, pour chaque source', function (Closure $make, string $prefix) {
    $now = jrFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();

    $make($map, mandatePlayer($map['cityA'], ['pseudo' => 'Present']), $now->copy()->subDays(2), 0);
    $make($map, null, $now->copy()->subDays(3), 1);

    $texts = jrTexts(jrGet($this, $admin));

    expect($texts)->toContain($prefix.'Present')
        ->and($texts)->toContain($prefix.'personnage supprimé');
})->with(fn () => collect(jrEconomySources())->map(fn ($s) => [$s[0], $s[1]])->all());

test('le journal ne lit jamais le contenu d\'une inscription de stock ni d\'une naissance : ni requête sur `payload`, ni texte collé dans la page', function () {
    $now = jrFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    $author = mandatePlayer($map['cityA'], ['pseudo' => 'Scribe']);
    $at = $now->copy()->subDays(2);

    ProvinceInventorySnapshot::create([
        'province_id' => $map['provinceA']->id, 'taken_on' => '2026-12-12', 'character_id' => $author->id, 'office_key' => 'commissaire_commerce',
        'payload' => 'SECRET-INVENTAIRE-PROVINCE', 'created_at' => $at, 'updated_at' => $at,
    ]);
    CityInventorySnapshot::create([
        'city_id' => $map['cityA']->id, 'taken_on' => '2026-12-12', 'character_id' => $author->id, 'office_key' => 'mayor',
        'payload' => 'SECRET-INVENTAIRE-VILLE', 'created_at' => $at, 'updated_at' => $at,
    ]);
    LivestockBirth::create([
        'province_id' => $map['provinceA']->id, 'born_on' => '2026-12-12', 'character_id' => $author->id,
        'payload' => ['species' => 'SECRET-NAISSANCE'], 'created_at' => $at, 'updated_at' => $at,
        'withdrawn_at' => $now->copy()->subDay(), 'withdrawn_by_character_id' => $author->id,
    ]);

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });
    $response = jrGet($this, $admin);

    // Le fait, le lieu et l'auteur sont bien là : la lecture a eu lieu.
    $texts = jrTexts($response);
    expect($texts)->toContain('Stocks inscrits : Artois par Scribe')
        ->and($texts)->toContain('Stocks inscrits : Arras par Scribe')
        ->and($texts)->toContain('Naissance déclarée : Artois par Scribe')
        ->and($texts)->toContain('Naissance retirée : Artois par Scribe');

    foreach (['SECRET-INVENTAIRE-PROVINCE', 'SECRET-INVENTAIRE-VILLE', 'SECRET-NAISSANCE'] as $secret) {
        $response->assertDontSee($secret);
    }

    foreach (['province_inventory_snapshots', 'city_inventory_snapshots', 'livestock_births'] as $table) {
        $onTable = array_values(array_filter($queries, fn (string $sql) => str_contains($sql, $table)));
        expect($onTable)->not->toBeEmpty("aucune requête du journal sur $table");
        foreach ($onTable as $sql) {
            expect($sql)->not->toContain('payload')
                ->and($sql)->not->toMatch('/^select\s+(\S+\.)?\*/i');
        }
    }
});

// ─── C. Filtre par domaine ──────────────────────────────────────────────────────────────────────

test('sans paramètre, ou avec une valeur inconnue, le journal montre tous les domaines', function (string $query) {
    jrFreeze();
    $admin = mandateAdmin();
    jrSeedAllDomains(mandateMap());

    $response = jrGet($this, $admin, $query);

    expect($response->viewData('recentActivity')->pluck('domain')->unique()->sort()->values()->all())
        ->toBe(['accounts', 'animation', 'economy', 'mandates'])
        ->and($response->viewData('journalDomain'))->toBeNull();
})->with(['aucun' => [''], 'inconnu' => ['?domain=nimporte'], 'vide' => ['?domain='], 'liste' => ['?domain[]=accounts']]);

test('un domaine ne montre que ses événements', function (string $domain, array $own, array $others) {
    jrFreeze();
    $admin = mandateAdmin();
    jrSeedAllDomains(mandateMap());

    $response = jrGet($this, $admin, '?domain='.$domain);
    $feed = $response->viewData('recentActivity');
    $texts = jrTexts($response);

    expect($response->viewData('journalDomain'))->toBe($domain)
        ->and($feed)->not->toBeEmpty()
        ->and($feed->pluck('domain')->unique()->all())->toBe([$domain]);

    foreach ($own as $prefix) {
        expect(collect($texts)->contains(fn ($t) => str_starts_with($t, $prefix)))->toBeTrue("« $prefix » manque dans $domain");
    }
    foreach ($others as $prefix) {
        expect(collect($texts)->contains(fn ($t) => str_starts_with($t, $prefix)))->toBeFalse("« $prefix » ne devrait pas être dans $domain");
    }
})->with([
    'comptes' => ['accounts', ['Nouveau compte : ', 'Personnage créé : '], ['Mandat approuvé', 'Naissance déclarée', 'Activité créée']],
    'mandats' => ['mandates', ['Mandat approuvé : '], ['Nouveau compte', 'Personnage créé', 'Naissance déclarée', 'Activité créée']],
    'économie' => ['economy', ['Naissance déclarée : '], ['Nouveau compte', 'Personnage créé', 'Mandat approuvé', 'Activité créée']],
    'animation' => ['animation', ['Activité créée : '], ['Nouveau compte', 'Personnage créé', 'Mandat approuvé', 'Naissance déclarée']],
]);

test('la page porte les six liens du filtre, et seul celui du domaine en cours porte aria-current="true"', function (?string $current) {
    jrFreeze();
    $admin = mandateAdmin();

    $html = jrGet($this, $admin, $current === null ? '' : '?domain='.$current)->getContent();

    expect(preg_match('/<nav[^>]*data-testid="journal-filter".*?<\/nav>/s', $html, $nav))->toBe(1);
    preg_match_all('/<a\s+href="([^"]*)"([^>]*)>\s*([^<]*?)\s*<\/a>/s', $nav[0], $links, PREG_SET_ORDER);

    $expected = [[null, 'Tout'], ['accounts', 'Comptes'], ['mandates', 'Mandats'], ['economy', 'Économie'], ['animation', 'Animation'], ['security', 'Sécurité']];
    expect(array_column($links, 3))->toBe(array_column($expected, 1));

    foreach (array_column($expected, 0) as $i => $domain) {
        $href = html_entity_decode($links[$i][1]);
        $domain === null
            ? expect($href)->not->toContain('domain=')
            : expect($href)->toContain('domain='.$domain);
        expect(str_contains($links[$i][2], 'aria-current="true"'))->toBe($domain === $current, "lien « {$links[$i][3]} »");
    }
})->with([null, 'accounts', 'mandates', 'economy', 'animation', 'security']);

test('une valeur inconnue du filtre laisse « Tout » comme lien en cours', function () {
    jrFreeze();
    $html = jrGet($this, mandateAdmin(), '?domain=nimporte')->getContent();

    preg_match('/<nav[^>]*data-testid="journal-filter".*?<\/nav>/s', $html, $nav);

    expect(substr_count($nav[0], 'aria-current="true"'))->toBe(1)
        ->and($nav[0])->toMatch('/aria-current="true"[^>]*>\s*Tout\s*</s');
});

// ─── D. Regroupement par jour ───────────────────────────────────────────────────────────────────

test('les événements sont groupés par jour civil de Paris, du plus récent au plus ancien (23:30 UTC est déjà le lendemain)', function (string $now, string $lateUtc, string $lateDay, string $earlyUtc, string $earlyDay) {
    jrFreeze($now);
    $admin = mandateAdmin();
    $map = mandateMap();
    Character::factory()->create(['pseudo' => 'Tard', 'user_id' => $admin->id, 'city_id' => null, 'created_at' => Carbon::parse($lateUtc, 'UTC')]);
    Character::factory()->create(['pseudo' => 'Tot', 'user_id' => $admin->id, 'city_id' => null, 'created_at' => Carbon::parse($earlyUtc, 'UTC')]);

    $days = collect(jrGet($this, $admin)->viewData('journalDays'))
        ->mapWithKeys(fn ($day) => [$day['date']->toDateString() => $day['events']->pluck('text')->all()]);

    expect($days[$lateDay])->toBe(['Personnage créé : Tard'])
        ->and($days[$earlyDay])->toBe(['Personnage créé : Tot'])
        ->and($days->keys()->all())->toBe($days->keys()->sortDesc()->values()->all())
        ->and($days->keys()->search($lateDay))->toBeLessThan($days->keys()->search($earlyDay));
})->with([
    'hiver (UTC+1)' => ['2026-12-14 12:00:00', '2026-12-10 23:30:00', '2026-12-11', '2026-12-10 22:30:00', '2026-12-10'],
    'été (UTC+2)' => ['2026-07-14 12:00:00', '2026-07-10 22:30:00', '2026-07-11', '2026-07-10 21:30:00', '2026-07-10'],
]);

test('le jour en cours est toujours présent, même vide ; un autre jour sans événement ne fait pas de bloc', function () {
    $now = jrFreeze();
    $admin = mandateAdmin();
    // Le compte administrateur (créé et adresse confirmée) date de 5 jours : aujourd'hui n'a rien.
    User::whereKey($admin->id)->update(['created_at' => $now->copy()->subDays(5), 'email_verified_at' => $now->copy()->subDays(5)]);
    Character::factory()->create(['pseudo' => 'Ancien', 'user_id' => $admin->id, 'city_id' => null, 'created_at' => $now->copy()->subDays(3)]);

    $response = jrGet($this, $admin);
    $days = $response->viewData('journalDays');

    expect($days)->toHaveCount(3)
        ->and($days[0]['is_today'])->toBeTrue()
        ->and($days[0]['events'])->toBeEmpty()
        ->and($days[0]['date']->toDateString())->toBe('2026-12-14')
        ->and(array_column($days, 'is_today'))->toBe([true, false, false])
        // 3 jours et 5 jours avant : les jours entre les deux n'existent pas.
        ->and(array_map(fn ($d) => $d['date']->toDateString(), $days))->toBe(['2026-12-14', '2026-12-11', '2026-12-09']);
    $response->assertSee('Aucun événement aujourd\'hui.');
});

test('le jour en cours est présent même quand le journal est entièrement vide', function () {
    $now = jrFreeze();
    $admin = mandateAdmin();
    User::whereKey($admin->id)->update(['created_at' => $now->copy()->subDays(40), 'email_verified_at' => $now->copy()->subDays(40)]);

    $response = jrGet($this, $admin);
    $days = $response->viewData('journalDays');

    expect($response->viewData('recentActivity'))->toBeEmpty()
        ->and($days)->toHaveCount(1)
        ->and($days[0]['is_today'])->toBeTrue()
        ->and($days[0]['events'])->toBeEmpty();
    $response->assertSee('Aucun événement aujourd\'hui.');
});

test('le message « Aucun événement aujourd\'hui. » n\'apparaît pas quand le jour en cours a des événements', function () {
    jrFreeze();

    jrGet($this, mandateAdmin())->assertDontSee('Aucun événement aujourd\'hui.');
});

test('dans la page, le jour en cours est ouvert, les autres fermés, et chaque titre dit le nombre d\'événements', function () {
    $now = jrFreeze();
    $admin = mandateAdmin();
    // L'adresse de l'administrateur a été confirmée hors de la fenêtre : aujourd'hui ne porte que la création de son compte.
    User::whereKey($admin->id)->update(['email_verified_at' => $now->copy()->subDays(40)]);
    foreach (['Premier', 'Second'] as $pseudo) {
        Character::factory()->create(['pseudo' => $pseudo, 'user_id' => $admin->id, 'city_id' => null, 'created_at' => $now->copy()->subDays(4)]);
    }
    Character::factory()->create(['pseudo' => 'Seul', 'user_id' => $admin->id, 'city_id' => null, 'created_at' => $now->copy()->subDays(6)]);

    $html = jrGet($this, $admin)->getContent();
    preg_match_all('/<details([^>]*?)data-testid="journal-day"\s+data-day="([^"]+)">\s*<summary[^>]*>(.*?)<\/summary>/s', $html, $blocks, PREG_SET_ORDER);

    $byDay = [];
    foreach ($blocks as $block) {
        $byDay[$block[2]] = [
            'open' => str_contains($block[1], 'open'),
            'title' => trim(preg_replace('/\s+/', ' ', strip_tags($block[3]))),
        ];
    }

    // Aujourd'hui (14/12) : le compte administrateur ; 10/12 : deux personnages ; 8/12 : un.
    expect(array_keys($byDay))->toBe(['2026-12-14', '2026-12-10', '2026-12-08'])
        ->and($byDay['2026-12-14']['open'])->toBeTrue()
        ->and($byDay['2026-12-10']['open'])->toBeFalse()
        ->and($byDay['2026-12-08']['open'])->toBeFalse()
        ->and($byDay['2026-12-14']['title'])->toEndWith(', 1 événement')
        ->and($byDay['2026-12-10']['title'])->toEndWith(', 2 événements')
        ->and($byDay['2026-12-08']['title'])->toEndWith(', 1 événement');
});

// ─── E. Animation ───────────────────────────────────────────────────────────────────────────────

test('chaque ligne d\'Animation porte son badge « Sans compte » ou « Avec compte » ; les autres domaines n\'en ont pas', function () {
    jrFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    activateRewardsType();
    $decode = AnimActivityType::where('key', 'decode')->firstOrFail();
    $rewards = AnimActivityType::where('key', 'rewards')->firstOrFail();
    $province = $map['provinceA']->id;

    $decodeWorkflow = app(DecodeWorkflow::class);
    $gridWorkflow = app(RewardsGridWorkflow::class);
    $decodeWorkflow->create(mandatePlayer($map['cityA'], ['pseudo' => 'Privé1']), $decode, ['name' => 'Coffre Privé', 'slug' => 'coffre-prive', 'province_id' => $province]);
    $decodeWorkflow->createAnonymous($decode, ['name' => 'Coffre Anonyme', 'slug' => 'coffre-anonyme', 'organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe'], null);
    $gridWorkflow->create(mandatePlayer($map['cityA2'], ['pseudo' => 'Privé2']), $rewards, ['name' => 'Grille Privée', 'slug' => 'grille-privee', 'width' => 3, 'height' => 3, 'province_id' => $province]);
    $gridWorkflow->createAnonymous($rewards, ['name' => 'Grille Anonyme', 'slug' => 'grille-anonyme', 'width' => 3, 'height' => 3, 'province_id' => $province, 'organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe'], null);

    $response = jrGet($this, $admin);

    expect(jrEvent($response, 'Activité créée : « Coffre Privé » par Privé1')['badge'])->toBe('with_account')
        ->and(jrEvent($response, 'Activité créée : « Coffre Anonyme » par Artifice')['badge'])->toBe('without_account')
        ->and(jrEvent($response, 'Grille créée : « Grille Privée » par Privé2')['badge'])->toBe('with_account')
        ->and(jrEvent($response, 'Grille créée : « Grille Anonyme » par Artifice')['badge'])->toBe('without_account');

    // Toute ligne d'Animation a un badge, aucune autre n'en a (comptes, personnages).
    $feed = $response->viewData('recentActivity');
    expect($feed->where('domain', 'animation')->pluck('badge')->all())->each->toBeIn(['with_account', 'without_account'])
        ->and($feed->where('domain', '!=', 'animation')->pluck('badge')->filter()->all())->toBe([])
        ->and($feed->where('domain', '!=', 'animation'))->not->toBeEmpty();

    $response->assertSee('Sans compte')->assertSee('Avec compte');
});

test('sans compte, chaque étape d\'une activité nomme l\'organisateur saisi : lancée, clôturée, tirée, clôturée sans tirage', function () {
    jrFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    activateRewardsType();
    $decode = AnimActivityType::where('key', 'decode')->firstOrFail();
    $rewards = AnimActivityType::where('key', 'rewards')->firstOrFail();
    $grid = fn (string $name, string $slug) => ['name' => $name, 'slug' => $slug, 'width' => 3, 'height' => 3, 'province_id' => $map['provinceA']->id, 'organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe'];

    // Les dates des étapes sont posées en base : le journal ne lit qu'elles, et ce test ne juge que le texte de la ligne.
    $activity = app(DecodeWorkflow::class)->createAnonymous($decode, ['name' => 'Coffre Anonyme', 'slug' => 'coffre-anonyme', 'organizer_name' => 'Artifice', 'password' => 'un-bon-mot-de-passe'], null);
    $activity->forceFill(['launched_at' => now()->subHours(2), 'closed_at' => now()->subHour()])->save();
    $drawn = app(RewardsGridWorkflow::class)->createAnonymous($rewards, $grid('Grille Tirée', 'grille-tiree'), null);
    $drawn->forceFill(['drawn_at' => now()->subHours(2), 'closed_at' => now()->subHour()])->save();
    $undrawn = app(RewardsGridWorkflow::class)->createAnonymous($rewards, $grid('Grille Vide', 'grille-vide'), null);
    $undrawn->forceFill(['closed_at' => now()->subHour()])->save();

    $response = jrGet($this, $admin);

    foreach ([
        'Activité lancée : « Coffre Anonyme » par Artifice',
        'Activité clôturée : « Coffre Anonyme » par Artifice',
        'Grille tirée : « Grille Tirée » par Artifice',
        'Grille clôturée : « Grille Tirée » par Artifice',
        'Grille clôturée sans tirage : « Grille Vide » par Artifice',
    ] as $line) {
        expect(jrEvent($response, $line)['badge'])->toBe('without_account');
    }
});

test('la page n\'affiche aucun badge quand le journal n\'a aucune ligne d\'Animation', function () {
    jrFreeze();
    $admin = mandateAdmin();
    Character::factory()->create(['pseudo' => 'Simple', 'user_id' => $admin->id, 'city_id' => null]);

    jrGet($this, $admin)->assertSee('Personnage créé : Simple')->assertDontSee('Sans compte')->assertDontSee('Avec compte');
});

test('une grille close sans tirage dit « sans tirage » ; close après un tirage, non', function () {
    jrFreeze();
    $admin = mandateAdmin();
    $map = mandateMap();
    activateRewardsType();
    $type = AnimActivityType::where('key', 'rewards')->firstOrFail();
    $workflow = app(RewardsGridWorkflow::class);
    $data = fn (string $name, string $slug) => ['name' => $name, 'slug' => $slug, 'width' => 3, 'height' => 3, 'province_id' => $map['provinceA']->id];

    // Close sans avoir été tirée.
    $undrawnOwner = mandatePlayer($map['cityA'], ['pseudo' => 'Sans tirage']);
    $undrawn = $workflow->create($undrawnOwner, $type, $data('Jamais Tirée', 'jamais-tiree'));
    $workflow->close($undrawnOwner, $undrawn);

    // Tirée, puis close.
    $drawnOwner = mandatePlayer($map['cityA2'], ['pseudo' => 'Avec tirage']);
    $drawn = $workflow->create($drawnOwner, $type, $data('Bien Tirée', 'bien-tiree'));
    $workflow->addLots($drawnOwner, $drawn, array_map(fn ($i) => "Lot $i", range(1, 9)));
    $workflow->draw($drawnOwner, $drawn->refresh());
    $workflow->close($drawnOwner, $drawn->refresh());

    expect($undrawn->refresh()->drawn_at)->toBeNull()
        ->and($drawn->refresh()->drawn_at)->not->toBeNull();

    $response = jrGet($this, $admin);
    $texts = jrTexts($response);

    // Chaque étape nomme l'organisateur, comme la ligne de création (décision de Greg, 14/12/2026).
    expect($texts)->toContain('Grille clôturée sans tirage : « Jamais Tirée » par Sans tirage')
        ->and($texts)->not->toContain('Grille clôturée : « Jamais Tirée » par Sans tirage')
        ->and($texts)->toContain('Grille clôturée : « Bien Tirée » par Avec tirage')
        ->and($texts)->not->toContain('Grille clôturée sans tirage : « Bien Tirée » par Avec tirage')
        ->and($texts)->toContain('Grille tirée : « Bien Tirée » par Avec tirage')
        ->and($texts)->not->toContain('Grille tirée : « Jamais Tirée » par Sans tirage');
    $response->assertSee('Grille clôturée sans tirage : « Jamais Tirée » par Sans tirage', false);
});

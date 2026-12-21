<?php

namespace App\Services;

use App\Models\AnimCarrouselCompetition;
use App\Models\AnimDecodeActivity;
use App\Models\AnimRewardsGrid;
use App\Models\Character;
use App\Models\City;
use App\Models\CityInventorySettings;
use App\Models\CityInventorySnapshot;
use App\Models\CouncilMandate;
use App\Models\CouncilOffice;
use App\Models\CouncilOfficePeriod;
use App\Models\CustomsOfficer;
use App\Models\CustomsReport;
use App\Models\CustomsWatchlistEntry;
use App\Models\FinanceReport;
use App\Models\LivestockBirth;
use App\Models\Mandate;
use App\Models\MayorMandate;
use App\Models\MineReport;
use App\Models\Province;
use App\Models\ProvinceFeedPrice;
use App\Models\ProvinceInventorySnapshot;
use App\Models\ProvinceMinePrice;
use App\Models\ProvinceSecuritySettings;
use App\Models\User;
use App\Support\CouncilWaiting;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Journal du tableau de bord d'administration (« Activité récente »). AUCUNE table de journal : chaque affichage relit les
 * tables existantes, source par source, sur les 30 derniers jours. Un changement n'y figure donc que si une colonne en garde
 * la date, et il n'est signé que si une colonne nomme son auteur : une réouverture d'activité, une entrée de liste retirée
 * ou une demande retirée, que rien ne date, n'y sont pas.
 *
 * Chaque lecture est bornée par la DATE de ses événements, puis par une limite de sécurité (`SOURCE_LIMIT`) ; une lecture qui
 * l'atteint est nommée dans `truncated`, pour que l'écran le dise.
 *
 * 🔴 QUI, OÙ, QUAND, JAMAIS LE CONTENU (politique de confidentialité, §6 « Journal d'administration », décision de Greg du
 * 14/12/2026). Le journal montre toute action faite avec un compte, Salle des gardes comprise, pour mesurer l'utilisation du
 * site. Il ne lit, dans chaque table, que les colonnes de `COLUMNS` (identifiant, lieu, auteur, dates, statut ; pseudo d'un
 * personnage, nom d'un lieu) et n'ouvre aucune table de `FORBIDDEN_TABLES`. Ni inventaire, ni bilan, ni pseudo ou raison d'une
 * liste, ni COULEUR d'une liste, ni montant d'un prix, ni lot, ni proposition. `DashboardJournalColumnsTest` écoute chaque
 * requête et échoue sur toute autre colonne : c'est la vérification automatique que la politique annonce pour ce journal.
 *
 * Peu de requêtes : une table qui porte plusieurs événements (mandats, périodes de poste, douaniers) est lue UNE fois, et ses
 * événements sont tirés de chaque ligne ; les personnages, les villes, les provinces et les postes cités sont lus UNE fois pour
 * tout le journal (`loadRelated()`), jamais par relation.
 */
class DashboardJournal
{
    /** Profondeur du journal, en jours. Constante, jamais `config/*.php` (cache de configuration de la prod). */
    public const DAYS = 30;

    /**
     * Lignes lues par requête, au plus. La limite vaut par TABLE lue : une table qui porte plusieurs événements (un mandat :
     * demande, approbation, refus, révocation, expiration) en donne plus d'une ligne au journal. Les mandats (maire et conseil)
     * et les stocks (province et ville) lisent deux tables.
     */
    public const SOURCE_LIMIT = 300;

    /**
     * Inventaire d'une ville : `updated_by_character_id` est écrit par l'enregistrement de l'inventaire ET par un changement de
     * réglage. L'auteur n'est sûr que si la dernière écriture de la ligne EST l'enregistrement : `updated_at` entre
     * `inventory_saved_at` et `inventory_saved_at` + cette tolérance (les deux dates ne sont pas prises au même instant).
     */
    public const INVENTORY_AUTHOR_TOLERANCE = 2;

    public const ACCOUNTS = 'accounts';

    public const MANDATES = 'mandates';

    public const ECONOMY = 'economy';

    public const ANIMATION = 'animation';

    public const SECURITY = 'security';

    /**
     * Les SEULES colonnes que le journal lit dans chaque table. Toute lecture passe par `source()`, qui pose ce `select`.
     *
     * @var array<string, list<string>>
     */
    public const COLUMNS = [
        'users' => ['id', 'email', 'created_at', 'email_verified_at'],
        // Tables liées (auteur, lieu, poste) : le pseudo ou le nom, rien d'autre. Lues une fois pour tout le journal (`RELATED`).
        'characters' => ['id', 'pseudo', 'created_at'],
        'rk_cities' => ['id', 'city_name', 'province_id'],
        'rk_provinces' => ['id', 'province_name'],
        'council_offices' => ['id', 'key'],
        'mayor_mandates' => ['id', 'character_id', 'city_id', 'status', 'created_at', 'processed_at', 'revoked_at', 'holds_until'],
        'council_mandates' => ['id', 'character_id', 'province_id', 'status', 'created_at', 'processed_at', 'revoked_at', 'holds_until', 'pending_office_id', 'office_requested_at'],
        'council_office_periods' => ['id', 'council_mandate_id', 'council_office_id', 'started_at', 'ended_at'],
        'mine_reports' => ['id', 'province_id', 'character_id', 'created_at', 'replaced_by_id'],
        'province_mine_prices' => ['id', 'province_id', 'created_by_character_id', 'updated_by_character_id', 'created_at', 'updated_at'],
        'province_feed_prices' => ['id', 'province_id', 'created_by_character_id', 'updated_by_character_id', 'created_at', 'updated_at'],
        'province_inventory_snapshots' => ['id', 'province_id', 'character_id', 'created_at', 'replaced_by_id'],
        'city_inventory_snapshots' => ['id', 'city_id', 'character_id', 'created_at', 'replaced_by_id'],
        'city_inventory_settings' => ['id', 'city_id', 'updated_by_character_id', 'inventory_saved_at', 'updated_at'],
        'livestock_births' => ['id', 'province_id', 'character_id', 'created_at', 'withdrawn_at', 'withdrawn_by_character_id'],
        'finance_reports' => ['id', 'province_id', 'character_id', 'created_at', 'replaced_by_id'],
        'customs_reports' => ['id', 'city_id', 'character_id', 'created_at', 'replaced_by_id'],
        'customs_watchlist_entries' => ['id', 'province_id', 'added_by_character_id', 'created_at'],
        'customs_officers' => [
            'id', 'character_id', 'city_id', 'status', 'created_at', 'decided_at', 'decided_by_character_id', 'decision_level',
            'revoked_at', 'revoked_by_character_id', 'revocation_reason',
        ],
        'province_security_settings' => ['id', 'province_id', 'updated_by_character_id', 'updated_at'],
        'anim_decode_activities' => ['id', 'name', 'character_id', 'is_anonymous', 'organizer_name', 'created_at', 'launched_at', 'closed_at'],
        'anim_rewards_grids' => ['id', 'name', 'character_id', 'is_anonymous', 'organizer_name', 'created_at', 'drawn_at', 'closed_at'],
        // Le Carrousel : le nom de la compétition, son organisateur, ses deux dates. Jamais l'adresse, le lieu ni le décor.
        'anim_carrousel_competitions' => ['id', 'name', 'character_id', 'created_at', 'closed_at'],
    ];

    /**
     * Tables que le journal n'ouvre JAMAIS : inventaires et réglages personnels, réglages de province, réserves, et tout ce qui se passe à
     * l'intérieur d'une activité d'Animation (coffres, propositions, lots).
     *
     * @var list<string>
     */
    public const FORBIDDEN_TABLES = [
        'character_inventory_settings', 'province_inventory_settings',
        'character_inventory_reserves', 'city_inventory_reserves', 'province_inventory_reserves',
        'anim_decode_secrets', 'anim_decode_proposals', 'anim_rewards_lists',
    ];

    /**
     * Tables liées, lues une fois pour tout le journal : table → modèle, colonne du nom affiché.
     *
     * @var array<string, array{0: class-string<Model>, 1: string}>
     */
    private const RELATED = [
        'characters' => [Character::class, 'pseudo'],
        'rk_cities' => [City::class, 'city_name'],
        'rk_provinces' => [Province::class, 'province_name'],
        'council_offices' => [CouncilOffice::class, 'key'],
    ];

    /** Domaine → sources (méthodes de cette classe). L'ordre des domaines est celui du filtre de l'écran. */
    private const SOURCES = [
        self::ACCOUNTS => ['users', 'emailVerifications', 'characters'],
        self::MANDATES => ['mandates', 'officePeriods'],
        self::ECONOMY => [
            'mineReports', 'minePrices', 'minePriceChanges', 'stockSnapshots', 'cityInventorySaves',
            'births', 'withdrawnBirths', 'feedPrices', 'feedPriceChanges', 'financeReports',
        ],
        self::ANIMATION => [
            'decodeCreated', 'decodeLaunched', 'decodeClosed', 'gridsCreated', 'gridsDrawn', 'gridsClosed',
            'competitionsCreated', 'competitionsClosed',
        ],
        self::SECURITY => ['customsReports', 'watchlistAdditions', 'customsOfficers', 'securitySettings'],
    ];

    private Carbon $since;

    private Carbon $now;

    /** @var Collection<int, array<string, mixed>> */
    private Collection $events;

    /** @var list<string> */
    private array $truncated = [];

    /** @var array<string, array<int|string, true>> table liée → identifiants cités par les sources */
    private array $wanted = [];

    /** @var array<string, Collection<int|string, Model>> table liée → lignes lues, par identifiant */
    private array $related = [];

    /** @var list<Closure(): void> les lignes à écrire une fois les tables liées lues */
    private array $pending = [];

    /** @return list<string> */
    public static function domains(): array
    {
        return array_keys(self::SOURCES);
    }

    /** Le domaine demandé par l'adresse, ou null (« Tout ») s'il est absent ou inconnu. */
    public static function domain(mixed $value): ?string
    {
        return is_string($value) && isset(self::SOURCES[$value]) ? $value : null;
    }

    /**
     * Les événements des 30 derniers jours, du plus récent au plus ancien. Avec un domaine, seules ses sources sont interrogées.
     *
     * @return array{events: Collection<int, array<string, mixed>>, truncated: list<string>}
     */
    public function read(?string $domain = null): array
    {
        // En UTC, comme les dates en base : une horloge dans un autre fuseau décalerait la borne à la comparaison.
        $this->now = Carbon::now()->utc();
        $this->since = $this->now->copy()->subDays(self::DAYS);
        $this->events = collect();
        $this->truncated = [];
        $this->wanted = [];
        $this->related = [];
        $this->pending = [];

        // 1. Chaque source lit ses lignes et note les personnages, lieux et postes qu'elles citent.
        foreach (self::SOURCES as $key => $sources) {
            if ($domain !== null && $domain !== $key) {
                continue;
            }
            foreach ($sources as $source) {
                $this->{$source}($key);
            }
        }

        // 2. Les tables liées sont lues une fois ; 3. les lignes du journal sont écrites.
        $this->loadRelated();
        foreach ($this->pending as $write) {
            $write();
        }
        $this->pending = [];

        return [
            'events' => $this->events->sortByDesc('date')->values(),
            'truncated' => $this->truncated,
        ];
    }

    /**
     * Regroupe par jour civil (fuseau des mandats, Paris), du plus récent au plus ancien. Le jour en cours est TOUJOURS là, même
     * vide ; un autre jour sans événement ne fait pas de bloc.
     *
     * @param  Collection<int, array<string, mixed>>  $events
     * @return list<array{date: Carbon, is_today: bool, events: Collection<int, array<string, mixed>>}>
     */
    public static function byDay(Collection $events): array
    {
        $timezone = config('mandates.timezone', 'Europe/Paris');
        $today = Carbon::now($timezone)->toDateString();

        /** @var array<string, list<array<string, mixed>>> $groups */
        $groups = [$today => []];
        foreach ($events as $event) {
            $groups[$event['date']->copy()->setTimezone($timezone)->toDateString()][] = $event;
        }
        krsort($groups);

        $days = [];
        foreach ($groups as $day => $dayEvents) {
            $days[] = [
                'date' => Carbon::parse($day, $timezone),
                'is_today' => $day === $today,
                'events' => collect($dayEvents),
            ];
        }

        return $days;
    }

    // ─── Comptes ────────────────────────────────────────────────────────────────────────────────

    private function users(string $domain): void
    {
        $this->rows($this->source(User::class), 'created_at', 'users')
            ->each(fn (Model $u) => $this->push($domain, $u->getAttribute('created_at'), 'fa-user-plus', 'text-blue-400',
                __('dashboard.event_user_created', ['email' => $u->getAttribute('email')]), route('users')));
    }

    /** Adresses confirmées, datées de la confirmation. */
    private function emailVerifications(string $domain): void
    {
        $this->rows($this->source(User::class), 'email_verified_at', 'email_verifications')
            ->each(fn (Model $u) => $this->push($domain, $u->getAttribute('email_verified_at'), 'fa-envelope-circle-check', 'text-blue-400',
                __('dashboard.event_email_verified', ['email' => $u->getAttribute('email')]), route('users')));
    }

    private function characters(string $domain): void
    {
        $this->rows($this->source(Character::class), 'created_at', 'characters')
            ->each(fn (Model $c) => $this->push($domain, $c->getAttribute('created_at'), 'fa-user', 'text-green-400',
                __('dashboard.event_character_created', ['pseudo' => $c->getAttribute('pseudo')]), route('characters')));
    }

    // ─── Mandats ────────────────────────────────────────────────────────────────────────────────

    /**
     * Mandats de maire puis du conseil : UNE lecture par table (les lignes dont une date tombe dans la fenêtre, les plus
     * récemment créées d'abord), puis les événements de chaque ligne : demande, approbation, refus, révocation, expiration, et
     * pour le conseil la déclaration de poste en attente. Ni motif, ni message.
     */
    private function mandates(string $domain): void
    {
        foreach ([
            [MayorMandate::class, 'rk_cities', 'city_id', __('dashboard.mandate_mayor')],
            [CouncilMandate::class, 'rk_provinces', 'province_id', __('dashboard.mandate_council')],
        ] as [$model, $placeTable, $placeColumn, $type]) {
            $council = $model === CouncilMandate::class;

            $query = $this->source($model)->where(function (Builder $dates) use ($council) {
                $dates->where('created_at', '>=', $this->since)
                    ->orWhere('processed_at', '>=', $this->since)
                    ->orWhere('revoked_at', '>=', $this->since)
                    ->orWhereBetween('holds_until', [$this->since, $this->now]);
                if ($council) {
                    $dates->orWhere('office_requested_at', '>=', $this->since);
                }
            })->orderByDesc('id');

            $needs = ['characters' => ['character_id'], $placeTable => [$placeColumn]] + ($council ? ['council_offices' => ['pending_office_id']] : []);

            $this->later($this->limited($query, 'mandates'), $needs,
                fn (Model $mandate) => $this->mandateEvents($domain, $mandate, $placeTable, $placeColumn, $type));
        }
    }

    private function mandateEvents(string $domain, Model $mandate, string $placeTable, string $placeColumn, string $type): void
    {
        $status = $mandate->getAttribute('status');
        $line = [
            'pseudo' => $this->pseudo($mandate->getAttribute('character_id')),
            'type' => $type,
            'lieu' => $this->name($placeTable, $mandate->getAttribute($placeColumn)),
        ];

        // La demande garde sa ligne une fois traitée ; seule une demande encore en attente mène à la page des demandes.
        if ($this->recent($mandate->getAttribute('created_at'))) {
            $this->push($domain, $mandate->getAttribute('created_at'), 'fa-file-circle-plus', 'text-indigo-400',
                __('dashboard.event_mandate_pending', $line), $status === Mandate::PENDING ? route('mandates.pending') : null);
        }

        // `processed_at` date l'approbation comme le refus. Un mandat révoqué depuis garde la ligne de son approbation.
        if ($this->recent($mandate->getAttribute('processed_at'))) {
            if ($status === Mandate::APPROVED || $status === Mandate::REVOKED) {
                $this->push($domain, $mandate->getAttribute('processed_at'), 'fa-circle-check', 'text-indigo-400',
                    __('dashboard.event_mandate_approved', $line), route('mandates.running'));
            } elseif ($status === Mandate::REJECTED) {
                $this->push($domain, $mandate->getAttribute('processed_at'), 'fa-circle-xmark', 'text-indigo-400',
                    __('dashboard.event_mandate_rejected', $line), route('mandates.decisions'));
            }
        }

        if ($status === Mandate::REVOKED && $this->recent($mandate->getAttribute('revoked_at'))) {
            $this->push($domain, $mandate->getAttribute('revoked_at'), 'fa-ban', 'text-indigo-400',
                __('dashboard.event_mandate_revoked', $line), route('mandates.decisions'));
        }

        // Expiré : approuvé, `holds_until` passé. Il ne figure pas sur la page des refus et révocations : il mène à la page
        // « Historique » de sa province (le maire, par sa ville).
        $holdsUntil = $mandate->getAttribute('holds_until');
        if ($status === Mandate::APPROVED && $this->recent($holdsUntil) && Carbon::parse($holdsUntil)->lessThan($this->now)) {
            $provinceId = $placeTable === 'rk_cities'
                ? $this->relatedRow('rk_cities', $mandate->getAttribute('city_id'))?->getAttribute('province_id')
                : $mandate->getAttribute('province_id');

            $this->push($domain, $holdsUntil, 'fa-hourglass-end', 'text-indigo-400',
                __('dashboard.event_mandate_expired', $line), route('mandates.history', array_filter(['province' => $provinceId])));
        }

        // Poste du conseil déclaré, tant que la déclaration attend (`office_requested_at` est effacé quand elle est traitée).
        if ($placeTable === 'rk_provinces' && $this->recent($mandate->getAttribute('office_requested_at'))) {
            $this->push($domain, $mandate->getAttribute('office_requested_at'), 'fa-scroll', 'text-indigo-400',
                __('dashboard.event_office_requested', $this->officeLine($mandate, $mandate->getAttribute('pending_office_id'))), route('mandates.pending'));
        }
    }

    /**
     * Postes du conseil pris et quittés : UNE lecture des périodes de poste, puis UNE de leurs mandats. « Pris » : une période
     * commencée (jamais une période à venir). « Quitté » : une période terminée, sauf celle qu'un conseiller garde en attendant
     * son successeur (`App\Support\CouncilWaiting`). La façon dont le poste a pris fin (`end_reason`) n'est pas lue.
     */
    private function officePeriods(string $domain): void
    {
        $query = $this->source(CouncilOfficePeriod::class)->where(function (Builder $dates) {
            $dates->whereBetween('started_at', [$this->since, $this->now])
                ->orWhereBetween('ended_at', [$this->since, $this->now]);
        })->orderByDesc('id');

        $periods = $this->limited($query, 'office_periods');
        if ($periods->isEmpty()) {
            return;
        }

        $mandates = $this->source(CouncilMandate::class)
            ->whereIn('id', $periods->map(fn (Model $period) => $period->getAttribute('council_mandate_id'))->unique()->values()->all())
            ->get()->keyBy('id');
        foreach ($mandates as $mandate) {
            $this->want('characters', $mandate->getAttribute('character_id'));
            $this->want('rk_provinces', $mandate->getAttribute('province_id'));
        }

        $waiting = CouncilWaiting::periodIds();

        $this->later($periods, ['council_offices' => ['council_office_id']], function (Model $period) use ($domain, $mandates, $waiting) {
            $mandate = $mandates->get($period->getAttribute('council_mandate_id'));
            if ($mandate === null) {
                return;
            }
            $line = $this->officeLine($mandate, $period->getAttribute('council_office_id'));

            $startedAt = $period->getAttribute('started_at');
            if ($this->recent($startedAt) && Carbon::parse($startedAt)->lessThanOrEqualTo($this->now)) {
                $this->push($domain, $startedAt, 'fa-user-tie', 'text-indigo-400', __('dashboard.event_office_started', $line), route('mandates.running'));
            }

            $endedAt = $period->getAttribute('ended_at');
            if ($this->recent($endedAt) && Carbon::parse($endedAt)->lessThanOrEqualTo($this->now) && ! in_array($period->getKey(), $waiting)) {
                $this->push($domain, $endedAt, 'fa-user-minus', 'text-indigo-400', __('dashboard.event_office_ended', $line),
                    route('mandates.history', array_filter(['province' => $mandate->getAttribute('province_id')])));
            }
        });
    }

    /** @return array{pseudo: string, office: string, lieu: string} */
    private function officeLine(Model $mandate, mixed $officeId): array
    {
        $key = $this->relatedRow('council_offices', $officeId)?->getAttribute('key');

        return [
            'pseudo' => $this->pseudo($mandate->getAttribute('character_id')),
            'office' => $key === null ? __('mandates.no_office') : __('mandates.offices.'.$key),
            'lieu' => $this->name('rk_provinces', $mandate->getAttribute('province_id')),
        ];
    }

    // ─── Économie ───────────────────────────────────────────────────────────────────────────────

    /** Relevés de mines ; celui qui en remplace un autre le dit. Le contenu (`payload`) n'est pas sélectionné. */
    private function mineReports(string $domain): void
    {
        $rows = $this->rows($this->source(MineReport::class), 'created_at', 'mine_reports');
        $replacing = $this->replacing(MineReport::class, $rows);

        $this->later($rows, ['characters' => ['character_id'], 'rk_provinces' => ['province_id']],
            fn (Model $r) => $this->push($domain, $r->getAttribute('created_at'), 'fa-file-lines', 'text-amber-400',
                __(isset($replacing[$r->getKey()]) ? 'dashboard.event_mine_report_replaced' : 'dashboard.event_mine_report',
                    $this->placeAndAuthor($r->getAttribute('province_id'), $r->getAttribute('character_id')))));
    }

    /** Prix des mines enregistrés (un nouveau jeu de prix). Les montants ne sont pas sélectionnés. */
    private function minePrices(string $domain): void
    {
        $this->later($this->rows($this->source(ProvinceMinePrice::class), 'created_at', 'mine_prices'),
            ['characters' => ['created_by_character_id'], 'rk_provinces' => ['province_id']],
            fn (Model $p) => $this->push($domain, $p->getAttribute('created_at'), 'crown-coin', 'text-amber-400',
                __('dashboard.event_mine_price', $this->placeAndAuthor($p->getAttribute('province_id'), $p->getAttribute('created_by_character_id'))),
                null, 'game'));
    }

    /**
     * Prix des mines corrigés : un jeu existant modifié en place (le serveur refuse un second jeu à la même date), `updated_at`
     * STRICTEMENT postérieur à la création. Seule la dernière correction d'un jeu est datable.
     */
    private function minePriceChanges(string $domain): void
    {
        $query = $this->source(ProvinceMinePrice::class)->whereColumn('updated_at', '>', 'created_at');

        $this->later($this->rows($query, 'updated_at', 'mine_price_changes'),
            ['characters' => ['updated_by_character_id'], 'rk_provinces' => ['province_id']],
            fn (Model $p) => $this->push($domain, $p->getAttribute('updated_at'), 'crown-coin', 'text-amber-400',
                __('dashboard.event_mine_price_changed', $this->placeAndAuthor($p->getAttribute('province_id'), $p->getAttribute('updated_by_character_id'))),
                null, 'game'));
    }

    /**
     * Inscriptions au Registre des stocks, province puis ville. Une ligne par inscription, datée du moment où elle est faite
     * (jamais du jour qu'elle vise) ; celle qui en remplace une autre le dit. Le contenu (`payload`) n'est pas sélectionné.
     */
    private function stockSnapshots(string $domain): void
    {
        foreach ([
            [ProvinceInventorySnapshot::class, 'rk_provinces', 'province_id'],
            [CityInventorySnapshot::class, 'rk_cities', 'city_id'],
        ] as [$model, $placeTable, $placeColumn]) {
            $rows = $this->rows($this->source($model), 'created_at', 'stock_snapshots');
            $replacing = $this->replacing($model, $rows);

            $this->later($rows, ['characters' => ['character_id'], $placeTable => [$placeColumn]],
                fn (Model $s) => $this->push($domain, $s->getAttribute('created_at'), 'fa-boxes-stacked', 'text-amber-400',
                    __(isset($replacing[$s->getKey()]) ? 'dashboard.event_stock_replaced' : 'dashboard.event_stock_recorded', [
                        'lieu' => $this->name($placeTable, $s->getAttribute($placeColumn)),
                        'pseudo' => $this->pseudo($s->getAttribute('character_id')),
                    ])));
        }
    }

    /**
     * Inventaire d'une ville enregistré (le dernier seulement : la ligne de la ville est réécrite à chaque fois). La ligne ne sort
     * que si son auteur est sûr (`INVENTORY_AUTHOR_TOLERANCE`) : après un changement de réglage, `updated_by_character_id` ne
     * désigne plus forcément qui a enregistré l'inventaire, et le journal se tait plutôt que de nommer quelqu'un d'autre.
     * Jamais l'inventaire d'un personnage ; le texte collé (`inventory`) et les réglages (`data`) ne sont pas sélectionnés.
     */
    private function cityInventorySaves(string $domain): void
    {
        $rows = $this->rows($this->source(CityInventorySettings::class), 'inventory_saved_at', 'city_inventory_saves')
            ->filter(function (Model $s) {
                $saved = Carbon::parse($s->getAttribute('inventory_saved_at'));
                $updated = Carbon::parse($s->getAttribute('updated_at'));

                return $updated->greaterThanOrEqualTo($saved)
                    && $updated->lessThanOrEqualTo($saved->copy()->addSeconds(self::INVENTORY_AUTHOR_TOLERANCE));
            });

        $this->later($rows, ['characters' => ['updated_by_character_id'], 'rk_cities' => ['city_id']],
            fn (Model $s) => $this->push($domain, $s->getAttribute('inventory_saved_at'), 'fa-box-archive', 'text-amber-400',
                __('dashboard.event_city_inventory_saved', [
                    'lieu' => $this->name('rk_cities', $s->getAttribute('city_id')),
                    'pseudo' => $this->pseudo($s->getAttribute('updated_by_character_id')),
                ])));
    }

    /** Naissances déclarées (Livre des naissances). Le contenu (`payload`) n'est pas sélectionné. */
    private function births(string $domain): void
    {
        $this->later($this->rows($this->source(LivestockBirth::class), 'created_at', 'births'),
            ['characters' => ['character_id'], 'rk_provinces' => ['province_id']],
            fn (Model $b) => $this->push($domain, $b->getAttribute('created_at'), 'fa-cow', 'text-amber-400',
                __('dashboard.event_birth_recorded', $this->placeAndAuthor($b->getAttribute('province_id'), $b->getAttribute('character_id')))));
    }

    /** Naissances retirées, datées du retrait et signées par qui a retiré. */
    private function withdrawnBirths(string $domain): void
    {
        $this->later($this->rows($this->source(LivestockBirth::class), 'withdrawn_at', 'withdrawn_births'),
            ['characters' => ['withdrawn_by_character_id'], 'rk_provinces' => ['province_id']],
            fn (Model $b) => $this->push($domain, $b->getAttribute('withdrawn_at'), 'fa-rotate-left', 'text-amber-400',
                __('dashboard.event_birth_withdrawn', $this->placeAndAuthor($b->getAttribute('province_id'), $b->getAttribute('withdrawn_by_character_id')))));
    }

    /**
     * Bilans financiers inscrits ; celui qui en remplace un autre le dit. Une ligne par inscription, datée du moment où elle est
     * faite (jamais du jour qu'elle vise). Le contenu (`payload`) n'est pas sélectionné.
     */
    private function financeReports(string $domain): void
    {
        $rows = $this->rows($this->source(FinanceReport::class), 'created_at', 'finance_reports');
        $replacing = $this->replacing(FinanceReport::class, $rows);

        $this->later($rows, ['characters' => ['character_id'], 'rk_provinces' => ['province_id']],
            fn (Model $r) => $this->push($domain, $r->getAttribute('created_at'), 'fa-coins', 'text-amber-400',
                __(isset($replacing[$r->getKey()]) ? 'dashboard.event_finance_report_replaced' : 'dashboard.event_finance_report',
                    $this->placeAndAuthor($r->getAttribute('province_id'), $r->getAttribute('character_id')))));
    }

    /** Prix du bétail enregistrés (un nouveau jeu de prix). Les montants ne sont pas sélectionnés. */
    private function feedPrices(string $domain): void
    {
        $this->later($this->rows($this->source(ProvinceFeedPrice::class), 'created_at', 'feed_prices'),
            ['characters' => ['created_by_character_id'], 'rk_provinces' => ['province_id']],
            fn (Model $p) => $this->push($domain, $p->getAttribute('created_at'), 'crown-coin', 'text-amber-400',
                __('dashboard.event_feed_price_recorded', $this->placeAndAuthor($p->getAttribute('province_id'), $p->getAttribute('created_by_character_id'))),
                null, 'game'));
    }

    /**
     * Prix du bétail modifiés : `updated_at` STRICTEMENT postérieur à la création (une création seule ne fait pas de seconde
     * ligne). `updated_at` est écrasé à chaque correction : seule la dernière est datable.
     */
    private function feedPriceChanges(string $domain): void
    {
        $query = $this->source(ProvinceFeedPrice::class)->whereColumn('updated_at', '>', 'created_at');

        $this->later($this->rows($query, 'updated_at', 'feed_price_changes'),
            ['characters' => ['updated_by_character_id'], 'rk_provinces' => ['province_id']],
            fn (Model $p) => $this->push($domain, $p->getAttribute('updated_at'), 'crown-coin', 'text-amber-400',
                __('dashboard.event_feed_price_changed', $this->placeAndAuthor($p->getAttribute('province_id'), $p->getAttribute('updated_by_character_id'))),
                null, 'game'));
    }

    // ─── Animation ──────────────────────────────────────────────────────────────────────────────
    // Création, étapes principales et clôture d'une activité, avec son nom et son organisateur ; jamais ce qui se passe à
    // l'intérieur (coffres percés, propositions, lots attribués : décision de Greg du 14/12/2026).

    private function decodeCreated(string $domain): void
    {
        $this->activityEvents($domain, AnimDecodeActivity::class, 'created_at', 'decode_created', 'rolling-dice-cup', 'dashboard.event_activity_created');
    }

    /** Premier lancement (`launched_at` n'est posé qu'une fois). */
    private function decodeLaunched(string $domain): void
    {
        $this->activityEvents($domain, AnimDecodeActivity::class, 'launched_at', 'decode_launched', 'rolling-dice-cup', 'dashboard.event_activity_launched');
    }

    private function decodeClosed(string $domain): void
    {
        $this->activityEvents($domain, AnimDecodeActivity::class, 'closed_at', 'decode_closed', 'rolling-dice-cup', 'dashboard.event_activity_closed');
    }

    private function gridsCreated(string $domain): void
    {
        $this->activityEvents($domain, AnimRewardsGrid::class, 'created_at', 'grids_created', 'podium', 'dashboard.event_grid_created');
    }

    /** Le tirage mène directement à `confirmed` (jamais `drawed`) et pose `drawn_at` et `confirmed_at` ensemble : `drawn_at` suffit. */
    private function gridsDrawn(string $domain): void
    {
        $this->activityEvents($domain, AnimRewardsGrid::class, 'drawn_at', 'grids_drawn', 'perspective-dice-six-faces-random', 'dashboard.event_grid_drawn');
    }

    /** Clôture d'une grille ; sans tirage (`drawn_at` nul), la ligne le dit. */
    private function gridsClosed(string $domain): void
    {
        $this->activityEvents($domain, AnimRewardsGrid::class, 'closed_at', 'grids_closed', 'checkered-flag',
            fn (Model $grid) => $grid->getAttribute('drawn_at') !== null ? 'dashboard.event_grid_closed' : 'dashboard.event_grid_closed_undrawn');
    }

    /** Le Carrousel : création d'une compétition. Toujours avec un compte ; l'organisateur supprimé depuis se lit « personnage supprimé ». */
    private function competitionsCreated(string $domain): void
    {
        $this->activityEvents($domain, AnimCarrouselCompetition::class, 'created_at', 'competitions_created', 'trophy', 'dashboard.event_competition_created');
    }

    /** Clôture d'une compétition (une réouverture efface `closed_at`, donc aussi cette ligne : limite connue). */
    private function competitionsClosed(string $domain): void
    {
        $this->activityEvents($domain, AnimCarrouselCompetition::class, 'closed_at', 'competitions_closed', 'trophy', 'dashboard.event_competition_closed');
    }

    /**
     * Une étape d'une activité d'Animation : son nom, son organisateur, le badge « Avec compte » / « Sans compte ».
     *
     * @param  class-string<Model>  $model
     * @param  string|Closure(Model): string  $text  clé du texte, ou ce qui la choisit d'après la ligne
     */
    private function activityEvents(string $domain, string $model, string $column, string $label, string $icon, string|Closure $text): void
    {
        $this->later($this->rows($this->source($model), $column, $label), ['characters' => ['character_id']],
            fn (Model $activity) => $this->push($domain, $activity->getAttribute($column), $icon, 'text-teal-400',
                __(is_string($text) ? $text : $text($activity), ['name' => $activity->getAttribute('name'), 'organizer' => $this->organizer($activity)]),
                route('anim.index'), 'game', $activity->getAttribute('is_anonymous') ? 'without_account' : 'with_account'));
    }

    /** Organisateur d'une activité : nom libre (sans compte) ou pseudo du personnage. */
    private function organizer(Model $activity): string
    {
        return $activity->getAttribute('is_anonymous')
            ? ($activity->getAttribute('organizer_name') ?? '?')
            : $this->pseudo($activity->getAttribute('character_id'));
    }

    /** Organisateur d'une activité d'Animation dont la relation `character` est chargée (alertes du tableau de bord, hors journal). */
    public static function organizerName(Model $activity): string
    {
        return $activity->getAttribute('is_anonymous')
            ? ($activity->getAttribute('organizer_name') ?? '?')
            : ($activity->getRelationValue('character')?->getAttribute('pseudo') ?? __('dashboard.deleted_character'));
    }

    // ─── Sécurité (la Salle des gardes) ─────────────────────────────────────────────────────────
    // Le fait, le lieu, l'auteur, la date. Jamais un bilan, un pseudo cité, une raison, ni la couleur d'une liste.

    /** Bilans de défense saisis ; celui qui en remplace un autre du même jour (complété ou corrigé) le dit. */
    private function customsReports(string $domain): void
    {
        $rows = $this->rows($this->source(CustomsReport::class), 'created_at', 'customs_reports');
        $replacing = $this->replacing(CustomsReport::class, $rows);

        $this->later($rows, ['characters' => ['character_id'], 'rk_cities' => ['city_id']],
            fn (Model $r) => $this->pushSecurity($domain, $r->getAttribute('created_at'), 'fa-shield-halved',
                __(isset($replacing[$r->getKey()]) ? 'dashboard.event_customs_report_corrected' : 'dashboard.event_customs_report', [
                    'lieu' => $this->name('rk_cities', $r->getAttribute('city_id')),
                    'pseudo' => $this->pseudo($r->getAttribute('character_id')),
                ])));
    }

    /** Entrées ajoutées à une liste. La ligne ne dit pas laquelle (rouge ou verte). */
    private function watchlistAdditions(string $domain): void
    {
        $this->later($this->rows($this->source(CustomsWatchlistEntry::class), 'created_at', 'watchlist_additions'),
            ['characters' => ['added_by_character_id'], 'rk_provinces' => ['province_id']],
            fn (Model $e) => $this->pushSecurity($domain, $e->getAttribute('created_at'), 'fa-list-check',
                __('dashboard.event_watchlist_added', $this->placeAndAuthor($e->getAttribute('province_id'), $e->getAttribute('added_by_character_id')))));
    }

    /**
     * Douaniers : UNE lecture de la table, puis les événements de chaque ligne. La demande (la ligne reste une fois traitée), la
     * validation ou le refus (`decided_at` ; un douanier révoqué depuis garde la ligne de sa validation), la révocation.
     */
    private function customsOfficers(string $domain): void
    {
        $query = $this->source(CustomsOfficer::class)->where(function (Builder $dates) {
            $dates->where('created_at', '>=', $this->since)
                ->orWhere('decided_at', '>=', $this->since)
                ->orWhere('revoked_at', '>=', $this->since);
        })->orderByDesc('id');

        $this->later($this->limited($query, 'customs_officers'),
            ['characters' => ['character_id', 'decided_by_character_id', 'revoked_by_character_id'], 'rk_cities' => ['city_id']],
            fn (Model $officer) => $this->officerEvents($domain, $officer));
    }

    private function officerEvents(string $domain, Model $officer): void
    {
        $line = [
            'pseudo' => $this->pseudo($officer->getAttribute('character_id')),
            'lieu' => $this->name('rk_cities', $officer->getAttribute('city_id')),
        ];

        if ($this->recent($officer->getAttribute('created_at'))) {
            $this->pushSecurity($domain, $officer->getAttribute('created_at'), 'fa-id-badge',
                __('dashboard.event_customs_requested', $line), route('customs.index'));
        }

        // Niveau 3 : l'administration a décidé, aucun personnage à nommer.
        if ($this->recent($officer->getAttribute('decided_at'))) {
            $by = (int) $officer->getAttribute('decision_level') === 3
                ? __('dashboard.customs_by_admin')
                : __('dashboard.customs_by', ['pseudo' => $this->pseudo($officer->getAttribute('decided_by_character_id'))]);

            $this->pushSecurity($domain, $officer->getAttribute('decided_at'), 'fa-id-badge',
                __($officer->getAttribute('status') === CustomsOfficer::REJECTED ? 'dashboard.event_customs_rejected' : 'dashboard.event_customs_approved',
                    $line + ['by' => $by]),
                route('customs.index'));
        }

        // `revocation_reason` est un CODE : il ne sert qu'à dire « pour inactivité » (tâche automatique) ou « par
        // l'administration », les deux cas sans personnage ; sinon la ligne nomme qui a révoqué (le douanier lui-même quand il
        // se retire).
        if ($this->recent($officer->getAttribute('revoked_at'))) {
            $by = match ($officer->getAttribute('revocation_reason')) {
                CustomsOfficer::REASON_INACTIVITY => __('dashboard.customs_inactivity'),
                CustomsOfficer::REASON_ADMIN => __('dashboard.customs_by_admin'),
                default => __('dashboard.customs_by', ['pseudo' => $this->pseudo($officer->getAttribute('revoked_by_character_id'))]),
            };

            $this->pushSecurity($domain, $officer->getAttribute('revoked_at'), 'fa-id-badge',
                __('dashboard.event_customs_revoked', $line + ['by' => $by]), route('customs.index'));
        }
    }

    /** Délai d'inactivité des douaniers réglé (le dernier réglage seulement). La valeur n'est pas sélectionnée. */
    private function securitySettings(string $domain): void
    {
        $this->later($this->rows($this->source(ProvinceSecuritySettings::class), 'updated_at', 'security_settings'),
            ['characters' => ['updated_by_character_id'], 'rk_provinces' => ['province_id']],
            fn (Model $s) => $this->pushSecurity($domain, $s->getAttribute('updated_at'), 'fa-sliders',
                __('dashboard.event_security_settings', $this->placeAndAuthor($s->getAttribute('province_id'), $s->getAttribute('updated_by_character_id')))));
    }

    // ─── Tables liées : lues une fois pour tout le journal ──────────────────────────────────────

    /**
     * Note les personnages, lieux et postes que ces lignes citent, et remet leur écriture à plus tard : les tables liées ne sont
     * lues qu'une fois, quand toutes les sources ont parlé (`loadRelated()`).
     *
     * @param  Collection<int, Model>  $rows
     * @param  array<string, list<string>>  $needs  table liée → colonnes de la ligne qui la désignent
     * @param  Closure(Model): void  $write
     */
    private function later(Collection $rows, array $needs, Closure $write): void
    {
        foreach ($rows as $row) {
            foreach ($needs as $table => $columns) {
                foreach ($columns as $column) {
                    $this->want($table, $row->getAttribute($column));
                }
            }
            $this->pending[] = fn () => $write($row);
        }
    }

    private function want(string $table, mixed $id): void
    {
        if ($id !== null) {
            $this->wanted[$table][$id] = true;
        }
    }

    /** UNE requête par table liée citée, réduite aux colonnes permises (`COLUMNS`). */
    private function loadRelated(): void
    {
        foreach (self::RELATED as $table => [$model]) {
            $ids = array_keys($this->wanted[$table] ?? []);

            $this->related[$table] = $ids === []
                ? collect()
                : $this->source($model)->whereIn('id', $ids)->get()->keyBy('id');
        }
    }

    private function relatedRow(string $table, mixed $id): ?Model
    {
        return $id === null ? null : ($this->related[$table] ?? collect())->get($id);
    }

    /** Le pseudo d'un personnage, ou « personnage supprimé » quand le lien vers lui a été coupé. */
    private function pseudo(mixed $characterId): string
    {
        return $this->relatedRow('characters', $characterId)?->getAttribute('pseudo') ?? __('dashboard.deleted_character');
    }

    /** Le nom d'une ville ou d'une province, ou « ? ». */
    private function name(string $table, mixed $id): string
    {
        return $this->relatedRow($table, $id)?->getAttribute(self::RELATED[$table][1]) ?? '?';
    }

    /** @return array{province: string, pseudo: string} */
    private function placeAndAuthor(mixed $provinceId, mixed $characterId): array
    {
        return [
            'province' => $this->name('rk_provinces', $provinceId),
            'pseudo' => $this->pseudo($characterId),
        ];
    }

    // ─── Outils ─────────────────────────────────────────────────────────────────────────────────

    /**
     * La requête d'une table, réduite aux colonnes permises (`COLUMNS`). Le journal ne lit aucune table autrement.
     *
     * @param  class-string<Model>  $model
     * @return Builder<Model>
     */
    private function source(string $model): Builder
    {
        /** @var Builder<Model> $query */
        $query = $model::query();

        return $query->select(self::COLUMNS[$query->getModel()->getTable()]);
    }

    /**
     * Parmi ces lignes, celles qui en remplacent une autre (une ligne plus ancienne pointe vers elles par `replaced_by_id`).
     *
     * @param  class-string<Model>  $model
     * @param  Collection<int, Model>  $rows
     * @return array<int|string, int|string> clé de la ligne remplaçante → rang
     */
    private function replacing(string $model, Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        return $model::query()->whereIn('replaced_by_id', $rows->map(fn (Model $row) => $row->getKey())->all())
            ->pluck('replaced_by_id')->flip()->all();
    }

    /** Vrai si cette date tombe dans la fenêtre du journal. */
    private function recent(mixed $date): bool
    {
        return $date !== null && Carbon::parse($date)->greaterThanOrEqualTo($this->since);
    }

    /**
     * Les lignes d'une source dont l'événement (`$column`) tombe dans la fenêtre, les plus récentes d'abord, au plus
     * `SOURCE_LIMIT`. Au-delà, la source est notée comme tronquée (`$label` : clé `dashboard.source_*`).
     *
     * @param  Builder<Model>  $query
     * @return Collection<int, Model>
     */
    private function rows(Builder $query, string $column, string $label): Collection
    {
        return $this->limited($query->where($column, '>=', $this->since)->orderByDesc($column), $label);
    }

    /**
     * Au plus `SOURCE_LIMIT` lignes d'une requête déjà bornée et triée ; au-delà, `$label` est noté comme tronqué.
     *
     * @param  Builder<Model>  $query
     * @return Collection<int, Model>
     */
    private function limited(Builder $query, string $label): Collection
    {
        /** @var Collection<int, Model> $rows */
        $rows = $query->limit(self::SOURCE_LIMIT + 1)->get();

        if ($rows->count() > self::SOURCE_LIMIT) {
            if (! in_array($label, $this->truncated, true)) {
                $this->truncated[] = $label;
            }

            return $rows->take(self::SOURCE_LIMIT);
        }

        return $rows;
    }

    private function push(string $domain, DateTimeInterface|string|null $date, string $icon, string $color, string $text, ?string $url = null, string $iconType = 'fa', ?string $badge = null): void
    {
        if ($date === null) {
            return;
        }

        $this->events->push([
            'date' => Carbon::parse($date),
            'domain' => $domain,
            'icon' => $icon,
            'icon_type' => $iconType,
            'color' => $color,
            'text' => $text,
            'url' => $url,
            'badge' => $badge,
        ]);
    }

    /** Une ligne de la Salle des gardes, à la couleur du module Sécurité (celle de sa cellule dans le bandeau du tableau de bord). */
    private function pushSecurity(string $domain, DateTimeInterface|string|null $date, string $icon, string $text, ?string $url = null): void
    {
        $this->push($domain, $date, $icon, 'text-red-400', $text, $url);
    }
}

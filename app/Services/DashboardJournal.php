<?php

namespace App\Services;

use App\Models\AnimDecodeActivity;
use App\Models\AnimDecodeProposal;
use App\Models\AnimRewardsGrid;
use App\Models\AnimRewardsList;
use App\Models\Character;
use App\Models\CityInventorySnapshot;
use App\Models\CouncilMandate;
use App\Models\LivestockBirth;
use App\Models\Mandate;
use App\Models\MayorMandate;
use App\Models\MineReport;
use App\Models\ProvinceFeedPrice;
use App\Models\ProvinceInventorySnapshot;
use App\Models\ProvinceMinePrice;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Journal du tableau de bord d'administration (« Activité récente »). AUCUNE table de journal : chaque affichage relit les
 * tables existantes, source par source, sur les 30 derniers jours. Un changement n'y figure donc que si une colonne en garde
 * la date : une réouverture d'activité ou la cause d'une clôture, que rien ne date, n'y sont pas.
 *
 * Chaque source est bornée par la DATE de son événement, puis par une limite de sécurité (`SOURCE_LIMIT`, les plus récentes) ;
 * une source qui l'atteint est nommée dans `truncated`, pour que l'écran le dise.
 *
 * 🔴 Le contenu chiffré d'une inscription de stock ou d'une naissance (`payload`) n'est JAMAIS sélectionné : le journal ne dit
 * que le fait, le lieu et l'auteur. Aucune source de la Salle des gardes (module Sécurité) : son auteur n'est jamais montré.
 */
class DashboardJournal
{
    /** Profondeur du journal, en jours. Constante, jamais `config/*.php` (cache de configuration de la prod). */
    public const DAYS = 30;

    /** Lignes lues par requête, au plus. Une source qui lit deux tables (mandats de maire et de conseil, stocks de province et de ville) en lit autant dans chacune. */
    public const SOURCE_LIMIT = 300;

    public const ACCOUNTS = 'accounts';

    public const MANDATES = 'mandates';

    public const ECONOMY = 'economy';

    public const ANIMATION = 'animation';

    /** Domaine → sources (méthodes de cette classe). L'ordre des domaines est celui du filtre de l'écran. */
    private const SOURCES = [
        self::ACCOUNTS => ['users', 'characters'],
        self::MANDATES => ['mandateRequests', 'mandateApprovals', 'mandateExpiries'],
        self::ECONOMY => ['mineReports', 'minePrices', 'minePriceChanges', 'stockSnapshots', 'births', 'withdrawnBirths', 'feedPrices', 'feedPriceChanges'],
        self::ANIMATION => [
            'decodeCreated', 'decodeLaunched', 'decodeClosed', 'secretsFound',
            'gridsCreated', 'gridsDrawn', 'gridsClosed', 'prizesAwarded',
        ],
    ];

    private Carbon $since;

    /** @var Collection<int, array<string, mixed>> */
    private Collection $events;

    /** @var list<string> */
    private array $truncated = [];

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
        $this->since = Carbon::now()->utc()->subDays(self::DAYS);
        $this->events = collect();
        $this->truncated = [];

        foreach (self::SOURCES as $key => $sources) {
            if ($domain !== null && $domain !== $key) {
                continue;
            }
            foreach ($sources as $source) {
                $this->{$source}($key);
            }
        }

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
        $this->rows(User::query(), 'created_at', 'users')
            ->each(fn (User $u) => $this->push($domain, $u->created_at, 'fa-user-plus', 'text-blue-400',
                __('dashboard.event_user_created', ['email' => $u->email]), route('users')));
    }

    private function characters(string $domain): void
    {
        $this->rows(Character::query(), 'created_at', 'characters')
            ->each(fn (Character $c) => $this->push($domain, $c->created_at, 'fa-user', 'text-green-400',
                __('dashboard.event_character_created', ['pseudo' => $c->pseudo]), route('characters')));
    }

    // ─── Mandats ────────────────────────────────────────────────────────────────────────────────

    /** @return list<array{0: class-string<Mandate>, 1: string, 2: string, 3: string}> modèle, relation du lieu, colonne du nom, libellé */
    private function mandateKinds(): array
    {
        return [
            [MayorMandate::class, 'city', 'city_name', __('dashboard.mandate_mayor')],
            [CouncilMandate::class, 'province', 'province_name', __('dashboard.mandate_council')],
        ];
    }

    /** @return array{pseudo: string, type: string, lieu: string} */
    private function mandateLine(Mandate $mandate, string $place, string $field, string $type): array
    {
        return [
            'pseudo' => self::pseudoOf($mandate->getRelationValue('character')),
            'type' => $type,
            'lieu' => $mandate->getRelationValue($place)?->getAttribute($field) ?? '?',
        ];
    }

    /** Demandes en attente. */
    private function mandateRequests(string $domain): void
    {
        foreach ($this->mandateKinds() as [$model, $place, $field, $type]) {
            $this->rows($model::where('status', Mandate::PENDING)->with(['character', $place]), 'created_at', 'mandate_requests')
                ->each(fn (Mandate $m) => $this->push($domain, $m->getAttribute('created_at'), 'fa-file-circle-plus', 'text-indigo-400',
                    __('dashboard.event_mandate_pending', $this->mandateLine($m, $place, $field, $type)), route('mandates.pending')));
        }
    }

    /** Mandats approuvés, datés de `processed_at`. */
    private function mandateApprovals(string $domain): void
    {
        foreach ($this->mandateKinds() as [$model, $place, $field, $type]) {
            $this->rows($model::where('status', Mandate::APPROVED)->with(['character', $place]), 'processed_at', 'mandate_approvals')
                ->each(fn (Mandate $m) => $this->push($domain, $m->getAttribute('processed_at'), 'fa-circle-check', 'text-indigo-400',
                    __('dashboard.event_mandate_approved', $this->mandateLine($m, $place, $field, $type)), route('mandates.running')));
        }
    }

    /**
     * Mandats expirés (approuvés, `holds_until` passé), datés de `holds_until`. Un mandat expiré ne figure pas sur la page des refus
     * et révocations : il mène à la page « Historique » de sa province (le maire, par sa ville).
     */
    private function mandateExpiries(string $domain): void
    {
        foreach ($this->mandateKinds() as [$model, $place, $field, $type]) {
            $query = $model::where('status', Mandate::APPROVED)->where('holds_until', '<', Carbon::now()->utc())->with(['character', $place]);

            $this->rows($query, 'holds_until', 'mandate_expiries')
                ->each(function (Mandate $m) use ($domain, $place, $field, $type) {
                    $provinceId = $m instanceof MayorMandate
                        ? $m->getRelationValue('city')?->getAttribute('province_id')
                        : $m->getAttribute('province_id');

                    $this->push($domain, $m->getAttribute('holds_until'), 'fa-hourglass-end', 'text-indigo-400',
                        __('dashboard.event_mandate_expired', $this->mandateLine($m, $place, $field, $type)),
                        route('mandates.history', array_filter(['province' => $provinceId])));
                });
        }
    }

    // ─── Économie ───────────────────────────────────────────────────────────────────────────────

    private function mineReports(string $domain): void
    {
        $this->rows(MineReport::with(['province', 'character']), 'created_at', 'mine_reports')
            ->each(fn (MineReport $r) => $this->push($domain, $r->created_at, 'fa-file-lines', 'text-amber-400',
                __('dashboard.event_mine_report', $this->placeAndAuthor($r->province?->province_name, $r->character))));
    }

    private function minePrices(string $domain): void
    {
        $this->rows(ProvinceMinePrice::with(['province', 'createdBy']), 'created_at', 'mine_prices')
            ->each(fn (ProvinceMinePrice $p) => $this->push($domain, $p->created_at, 'crown-coin', 'text-amber-400',
                __('dashboard.event_mine_price', $this->placeAndAuthor($p->province?->province_name, $p->createdBy)), null, 'game'));
    }

    /**
     * Prix des mines corrigés : un jeu existant modifié en place (le serveur refuse un second jeu à la même date), `updated_at`
     * STRICTEMENT postérieur à la création. Seule la dernière correction d'un jeu est datable.
     */
    private function minePriceChanges(string $domain): void
    {
        $query = ProvinceMinePrice::query()->whereColumn('updated_at', '>', 'created_at')->with(['province', 'updatedBy']);

        $this->rows($query, 'updated_at', 'mine_price_changes')
            ->each(fn (ProvinceMinePrice $p) => $this->push($domain, $p->updated_at, 'crown-coin', 'text-amber-400',
                __('dashboard.event_mine_price_changed', $this->placeAndAuthor($p->province?->province_name, $p->updatedBy)), null, 'game'));
    }

    /**
     * Inscriptions au Registre des stocks, province puis ville. Une ligne par inscription, datée du moment où elle est faite
     * (jamais du jour qu'elle vise) ; celle qui en remplace une autre le dit. Le contenu (`payload`) n'est pas sélectionné.
     */
    private function stockSnapshots(string $domain): void
    {
        foreach ([
            [ProvinceInventorySnapshot::class, 'province', 'province_id', 'province_name'],
            [CityInventorySnapshot::class, 'city', 'city_id', 'city_name'],
        ] as [$model, $place, $column, $field]) {
            /** @var Builder<Model> $query */
            $query = $model::query()
                ->select(['id', $column, 'character_id', 'created_at'])
                ->withExists('replaces')
                ->with([$place, 'character']);

            $this->rows($query, 'created_at', 'stock_snapshots')
                ->each(fn (Model $s) => $this->push($domain, $s->getAttribute('created_at'), 'fa-boxes-stacked', 'text-amber-400',
                    __($s->getAttribute('replaces_exists') ? 'dashboard.event_stock_replaced' : 'dashboard.event_stock_recorded', [
                        'lieu' => $s->getRelationValue($place)?->getAttribute($field) ?? '?',
                        'pseudo' => self::pseudoOf($s->getRelationValue('character')),
                    ])));
        }
    }

    /** Naissances déclarées (Livre des naissances). Le contenu (`payload`) n'est pas sélectionné. */
    private function births(string $domain): void
    {
        $query = LivestockBirth::query()->select(['id', 'province_id', 'character_id', 'created_at'])->with(['province', 'character']);

        $this->rows($query, 'created_at', 'births')
            ->each(fn (LivestockBirth $b) => $this->push($domain, $b->created_at, 'fa-cow', 'text-amber-400',
                __('dashboard.event_birth_recorded', $this->placeAndAuthor($b->province?->province_name, $b->character))));
    }

    /** Naissances retirées, datées du retrait et signées par qui a retiré. */
    private function withdrawnBirths(string $domain): void
    {
        $query = LivestockBirth::query()
            ->select(['id', 'province_id', 'withdrawn_at', 'withdrawn_by_character_id'])
            ->with(['province', 'withdrawnBy']);

        $this->rows($query, 'withdrawn_at', 'withdrawn_births')
            ->each(fn (LivestockBirth $b) => $this->push($domain, $b->withdrawn_at, 'fa-rotate-left', 'text-amber-400',
                __('dashboard.event_birth_withdrawn', $this->placeAndAuthor($b->province?->province_name, $b->withdrawnBy))));
    }

    /** Prix du bétail enregistrés (un nouveau jeu de prix). */
    private function feedPrices(string $domain): void
    {
        $this->rows(ProvinceFeedPrice::with(['province', 'createdBy']), 'created_at', 'feed_prices')
            ->each(fn (ProvinceFeedPrice $p) => $this->push($domain, $p->created_at, 'crown-coin', 'text-amber-400',
                __('dashboard.event_feed_price_recorded', $this->placeAndAuthor($p->province?->province_name, $p->createdBy)), null, 'game'));
    }

    /**
     * Prix du bétail modifiés : `updated_at` STRICTEMENT postérieur à la création (une création seule ne fait pas de seconde
     * ligne). `updated_at` est écrasé à chaque correction : seule la dernière est datable.
     */
    private function feedPriceChanges(string $domain): void
    {
        $query = ProvinceFeedPrice::query()->whereColumn('updated_at', '>', 'created_at')->with(['province', 'updatedBy']);

        $this->rows($query, 'updated_at', 'feed_price_changes')
            ->each(fn (ProvinceFeedPrice $p) => $this->push($domain, $p->updated_at, 'crown-coin', 'text-amber-400',
                __('dashboard.event_feed_price_changed', $this->placeAndAuthor($p->province?->province_name, $p->updatedBy)), null, 'game'));
    }

    // ─── Animation ──────────────────────────────────────────────────────────────────────────────

    private function decodeCreated(string $domain): void
    {
        $this->rows(AnimDecodeActivity::with('character'), 'created_at', 'decode_created')
            ->each(fn (AnimDecodeActivity $a) => $this->pushAnim($domain, $a->created_at, 'rolling-dice-cup',
                __('dashboard.event_activity_created', ['name' => $a->name, 'organizer' => self::organizerName($a)]), $a));
    }

    /** Premier lancement (`launched_at` n'est posé qu'une fois). */
    private function decodeLaunched(string $domain): void
    {
        $this->rows(AnimDecodeActivity::query(), 'launched_at', 'decode_launched')
            ->each(fn (AnimDecodeActivity $a) => $this->pushAnim($domain, $a->launched_at, 'rolling-dice-cup',
                __('dashboard.event_activity_launched', ['name' => $a->name]), $a));
    }

    private function decodeClosed(string $domain): void
    {
        $this->rows(AnimDecodeActivity::query(), 'closed_at', 'decode_closed')
            ->each(fn (AnimDecodeActivity $a) => $this->pushAnim($domain, $a->closed_at, 'rolling-dice-cup',
                __('dashboard.event_activity_closed', ['name' => $a->name]), $a));
    }

    /** Coffres percés : la proposition gagnante date le passage de l'activité en `relaunch`. */
    private function secretsFound(string $domain): void
    {
        $this->rows(AnimDecodeProposal::where('points', DecodeScoring::FOUND)->with('secret.activity'), 'created_at', 'secrets_found')
            ->each(fn (AnimDecodeProposal $p) => $this->pushAnim($domain, $p->created_at, 'rolling-dice-cup',
                __('dashboard.event_secret_found', ['name' => $p->secret->activity->name ?? '?', 'character' => $p->character_name ?? '?']),
                $p->secret?->activity));
    }

    private function gridsCreated(string $domain): void
    {
        $this->rows(AnimRewardsGrid::with('character'), 'created_at', 'grids_created')
            ->each(fn (AnimRewardsGrid $g) => $this->pushAnim($domain, $g->created_at, 'podium',
                __('dashboard.event_grid_created', ['name' => $g->name, 'organizer' => self::organizerName($g)]), $g));
    }

    /** Le tirage mène directement à `confirmed` (jamais `drawed`) et pose `drawn_at` et `confirmed_at` ensemble : `drawn_at` suffit. */
    private function gridsDrawn(string $domain): void
    {
        $this->rows(AnimRewardsGrid::query(), 'drawn_at', 'grids_drawn')
            ->each(fn (AnimRewardsGrid $g) => $this->pushAnim($domain, $g->drawn_at, 'perspective-dice-six-faces-random',
                __('dashboard.event_grid_drawn', ['name' => $g->name]), $g));
    }

    /** Clôture d'une grille ; sans tirage (`drawn_at` nul), la ligne le dit. */
    private function gridsClosed(string $domain): void
    {
        $this->rows(AnimRewardsGrid::query(), 'closed_at', 'grids_closed')
            ->each(fn (AnimRewardsGrid $g) => $this->pushAnim($domain, $g->closed_at, 'checkered-flag',
                __($g->wasDrawn() ? 'dashboard.event_grid_closed' : 'dashboard.event_grid_closed_undrawn', ['name' => $g->name]), $g));
    }

    /** Lots attribués (un nom de joueur posé sur la case), datés de `updated_at` du lot. */
    private function prizesAwarded(string $domain): void
    {
        $this->rows(AnimRewardsList::whereNotNull('player')->with('grid'), 'updated_at', 'prizes_awarded')
            ->each(fn (AnimRewardsList $l) => $this->pushAnim($domain, $l->updated_at, 'trophy',
                __('dashboard.event_prize_awarded', ['prize' => $l->name, 'winner' => $l->player, 'grid' => $l->grid->name ?? '?']),
                $l->grid));
    }

    /** Organisateur d'une activité d'Animation : nom libre (sans compte) ou pseudo du personnage. */
    public static function organizerName(AnimDecodeActivity|AnimRewardsGrid $activity): string
    {
        return $activity->is_anonymous
            ? ($activity->organizer_name ?? '?')
            : self::pseudoOf($activity->getRelationValue('character'));
    }

    /** Le pseudo d'un personnage, ou « personnage supprimé » quand le lien vers lui a été coupé. */
    private static function pseudoOf(?Model $character): string
    {
        return $character?->getAttribute('pseudo') ?? __('dashboard.deleted_character');
    }

    // ─── Outils ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Les lignes d'une source dont l'événement (`$column`) tombe dans la fenêtre, les plus récentes d'abord, au plus
     * `SOURCE_LIMIT`. Au-delà, la source est notée comme tronquée (`$label` : clé `dashboard.source_*`).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>
     */
    private function rows(Builder $query, string $column, string $label): Collection
    {
        /** @var Collection<int, TModel> $rows */
        $rows = $query->where($column, '>=', $this->since)
            ->orderByDesc($column)
            ->limit(self::SOURCE_LIMIT + 1)
            ->get();

        if ($rows->count() > self::SOURCE_LIMIT) {
            if (! in_array($label, $this->truncated, true)) {
                $this->truncated[] = $label;
            }

            return $rows->take(self::SOURCE_LIMIT);
        }

        return $rows;
    }

    /** @return array{province: string, pseudo: string} */
    private function placeAndAuthor(?string $province, ?Model $author): array
    {
        return [
            'province' => $province ?? '?',
            'pseudo' => self::pseudoOf($author),
        ];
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

    /** Une ligne d'Animation : icône du jeu, lien vers la surveillance, et badge « Avec compte » / « Sans compte » quand l'activité est connue. */
    private function pushAnim(string $domain, DateTimeInterface|string|null $date, string $icon, string $text, AnimDecodeActivity|AnimRewardsGrid|null $activity): void
    {
        $badge = $activity === null ? null : ($activity->is_anonymous ? 'without_account' : 'with_account');

        $this->push($domain, $date, $icon, 'text-teal-400', $text, route('anim.index'), 'game', $badge);
    }
}

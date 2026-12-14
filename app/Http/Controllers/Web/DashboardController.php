<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AnimDecodeSecret;
use App\Models\AnimRewardsGrid;
use App\Models\Character;
use App\Models\CouncilMandate;
use App\Models\Mandate;
use App\Models\MayorMandate;
use App\Models\MineReport;
use App\Models\ProvinceMinePrice;
use App\Models\User;
use App\Services\AccountDeletion;
use App\Services\DashboardJournal;
use App\Support\AnimKinds;
use App\Support\DeletionPath;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Application;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class DashboardController extends Controller
{
    public function index(Request $request, DashboardJournal $journal): View
    {
        // Bandeau de stats : un groupe par cellule (Comptes, Personnages, Mandats, Économie, Animation ; Sécurité est réservée).
        $counts = [
            'users' => [
                'total'      => User::count(),
                'unverified' => User::whereNull('email_verified_at')->count(),
            ],
            'characters' => [
                'total'   => Character::count(),
                'pending' => self::pendingCharactersCount(),
            ],
            'mandates' => [
                'running' => MayorMandate::running()->count() + CouncilMandate::running()->count(),
                'pending' => MayorMandate::where('status', Mandate::PENDING)->count()
                           + CouncilMandate::where('status', Mandate::PENDING)->count(),
            ],
            'economy' => [
                'reports'   => MineReport::where('active', true)->count(),
                'provinces' => ProvinceMinePrice::distinct()->count('province_id'),
                'latest'    => MineReport::where('active', true)->max('reported_at'),
            ],
            'animation' => [
                'secrets' => AnimDecodeSecret::where('status', false)->count(),
                'grids'   => AnimRewardsGrid::where('status', '!=', AnimRewardsGrid::CLOSED)->count(),
            ],
        ];

        $expiringMandates   = $this->expiringMandates();
        $inactiveActivities = $this->inactiveActivities();

        // Journal (« Activité récente ») : 30 derniers jours, filtré par domaine (`?domain=`), regroupé par jour.
        $journalDomain    = DashboardJournal::domain($request->query('domain'));
        $read             = $journal->read($journalDomain);
        $recentActivity   = $read['events'];
        $journalTruncated = $read['truncated'];
        $journalDays      = DashboardJournal::byDay($recentActivity);

        return view('dashboard', compact(
            'counts', 'expiringMandates', 'inactiveActivities',
            'recentActivity', 'journalDays', 'journalDomain', 'journalTruncated',
        ));
    }

    public function characters(Request $request): View
    {
        $characters = Character::with(['user', 'city.province.kingdom'])
            ->orderBy('id', 'ASC')->paginate(14);

        return view('characters', compact('characters'));
    }

    public function toggleValidation(Character $character): RedirectResponse
    {
        $character->update([
            'is_validated'             => ! $character->is_validated,
            'pending_residence_change' => false,
        ]);

        return redirect()->route('characters')
            ->with('status', $character->is_validated ? 'character-validated' : 'character-invalidated');
    }

    /**
     * @return Factory|Application|View|\Illuminate\Contracts\Foundation\Application
     */
    public function users(Request $request)
    {
        $search = trim((string) $request->query('search', ''));

        $users = User::with('characters')
            ->when($search !== '', function ($query) use ($search) {
                $query->where('email', 'like', "%{$search}%")
                    ->orWhereHas('characters', fn ($q) => $q->where('pseudo', 'like', "%{$search}%"));
            })
            ->orderBy('id', 'ASC')
            ->paginate(14)
            ->withQueryString();

        config([
            'sweetalert.confirm_delete_confirm_button_text' => __('Yes, delete it!'),
            'sweetalert.confirm_delete_cancel_button_text' => __('Cancel'),
        ]);
        confirmDelete(__('Delete this user?'));

        return view('users', ['users' => $users, 'search' => $search]);
    }

    public function destroyUser(User $user, AccountDeletion $deletion): RedirectResponse
    {
        $deletion->deleteUser($user, DeletionPath::Panel);

        return redirect()->route('users')->with('status', 'user-deleted');
    }

    /** Nombre de personnages non validés — pour la pastille de la sidebar. */
    public static function pendingCharactersCount(): int
    {
        return Character::where('is_validated', false)->count();
    }

    /** Mandats `running` dont `holds_until` tombe dans les 7 prochains jours et sans renouvellement en cours. */
    private function expiringMandates(): Collection
    {
        $soon = [Carbon::now(), Carbon::now()->addDays(7)];

        $mayors = MayorMandate::running()
            ->whereBetween('holds_until', $soon)
            ->whereNotExists(fn ($q) => $q->selectRaw(1)
                ->from('mayor_mandates as r')
                ->whereColumn('r.renews_id', 'mayor_mandates.id')
                ->whereIn('r.status', [Mandate::PENDING, Mandate::APPROVED]))
            ->with(['character', 'city'])
            ->get()
            ->map(fn ($m) => [
                'pseudo'  => $m->character?->pseudo ?? __('dashboard.deleted_character'),
                'type'    => __('dashboard.mandate_mayor'),
                'lieu'    => $m->city?->city_name ?? '?',
                'expires' => $m->holds_until->setTimezone(config('mandates.timezone'))->format('d/m/Y'),
            ]);

        $councils = CouncilMandate::running()
            ->whereBetween('holds_until', $soon)
            ->whereNotExists(fn ($q) => $q->selectRaw(1)
                ->from('council_mandates as r')
                ->whereColumn('r.renews_id', 'council_mandates.id')
                ->whereIn('r.status', [Mandate::PENDING, Mandate::APPROVED]))
            ->with(['character', 'province'])
            ->get()
            ->map(fn ($m) => [
                'pseudo'  => $m->character?->pseudo ?? __('dashboard.deleted_character'),
                'type'    => __('dashboard.mandate_council'),
                'lieu'    => $m->province?->province_name ?? '?',
                'expires' => $m->holds_until->setTimezone(config('mandates.timezone'))->format('d/m/Y'),
            ]);

        return $mayors->concat($councils)->sortBy('expires')->values();
    }

    /**
     * Activités non closes (tous les types d'`AnimKinds` : Décode le code, Grille des lots) dont la dernière action remonte à plus de
     * 23 jours (7 j avant la fermeture à 30 j, `anim:close-inactive`).
     */
    private function inactiveActivities(): Collection
    {
        $alerts = collect();

        foreach (AnimKinds::all() as $kind) {
            $model    = $kind['model'];
            $workflow = app($kind['workflow']);

            $model::where('status', '!=', $model::CLOSED)
                ->with(['character'])
                ->get()
                ->filter(fn ($a) => $workflow->lastActionAt($a)->lessThan(Carbon::now()->subDays(23)))
                ->each(function ($a) use ($workflow, $model, $alerts) {
                    $daysGone = (int) $workflow->lastActionAt($a)->diffInDays(Carbon::now());

                    $alerts->push([
                        'name'      => $a->name,
                        'organizer' => DashboardJournal::organizerName($a),
                        // `days` : le nom que le texte `dashboard.alert_inactive_line` attend (`:days`).
                        'days'      => $model::INACTIVITY_DAYS - $daysGone,
                    ]);
                });
        }

        return $alerts->sortBy('days')->values();
    }
}

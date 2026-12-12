<?php

use App\Console\Commands\PurgeAccounts;
use App\Exceptions\AccountNotPurgeable;
use App\Models\OfficeHistoryArchive;
use App\Models\User;
use App\Notifications\InactiveAccountNotice;
use App\Notifications\UnverifiedAccountReminder;
use App\Services\AccountDeletion;
use App\Services\AccountPurge;
use App\Support\DeletionPath;
use App\Support\LastSeen;
use App\Support\MandateHeartbeat;
use App\Support\PolicyChangelog;
use Database\Seeders\PassportClientSeeder;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

// Purge des comptes (legal/privacy). Horloge forcée : en prod, rien ne peut agir
// avant l'automne 2027 (§2.5) — ces tests sont le seul endroit où on la voit travailler.

const PURGE_NOW = '2026-10-04 09:00:00';

beforeEach(function () {
    Notification::fake();
    Carbon::setTestNow(PURGE_NOW);
    config(['accounts.enforce' => true]);
});

afterEach(fn () => Carbon::setTestNow());

function daysAgo(int $days): Carbon
{
    return Carbon::parse(PURGE_NOW)->subDays($days);
}

function verifiedAccount(?int $lastSeenDaysAgo, ?int $noticeDaysAgo = null): User
{
    return User::factory()->create([
        'last_seen_at' => $lastSeenDaysAgo === null ? null : daysAgo($lastSeenDaysAgo),
        'deletion_notice_sent_at' => $noticeDaysAgo === null ? null : daysAgo($noticeDaysAgo),
    ]);
}

function unverifiedAccount(int $createdDaysAgo, ?int $reminderDaysAgo = null): User
{
    return User::factory()->unverified()->create([
        'created_at' => daysAgo($createdDaysAgo),
        'last_seen_at' => daysAgo($createdDaysAgo),
        'deletion_notice_sent_at' => $reminderDaysAgo === null ? null : daysAgo($reminderDaysAgo),
    ]);
}

// ─── Comptes vérifiés : inactivité ─────────────────────────────────────────────────────────

test('préavis à 11 mois sans passage (335 jours), pas avant', function () {
    $due = verifiedAccount(335);
    $early = verifiedAccount(334);

    $this->artisan('accounts:purge')->assertSuccessful();

    Notification::assertSentTo($due, InactiveAccountNotice::class);
    Notification::assertNotSentTo($early, InactiveAccountNotice::class);
    expect($due->fresh()->deletion_notice_sent_at->toDateTimeString())->toBe(PURGE_NOW)
        ->and($early->fresh()->deletion_notice_sent_at)->toBeNull();
});

test('suppression à 12 mois ET 30 jours après le préavis — l\'un sans l\'autre ne suffit pas', function () {
    $due = verifiedAccount(365, 30);
    $noticeTooRecent = verifiedAccount(400, 29);
    $notInactiveEnough = verifiedAccount(364, 40);

    $this->artisan('accounts:purge')->assertSuccessful();

    expect(User::find($due->id))->toBeNull()
        ->and(User::find($noticeTooRecent->id))->not->toBeNull()
        ->and(User::find($notInactiveEnough->id))->not->toBeNull();
});

test('un joueur qui revient annule son préavis : il n\'est plus supprimable', function () {
    $user = verifiedAccount(340, 31);

    LastSeen::record($user->fresh());
    $this->artisan('accounts:purge')->assertSuccessful();

    expect(User::find($user->id))->not->toBeNull()
        ->and($user->fresh()->deletion_notice_sent_at)->toBeNull();
});

test('🔴 garde-fou : un compte inactif depuis 2 ans SANS préavis enregistré n\'est pas supprimé — il est prévenu', function () {
    $user = verifiedAccount(730);

    $this->artisan('accounts:purge')->assertSuccessful();

    expect(User::find($user->id))->not->toBeNull();
    Notification::assertSentTo($user, InactiveAccountNotice::class);
});

test('🔴 garde-fou : la suppression de la purge refuse tout compte sans avis, quel que soit l\'appelant', function (?int $noticeDaysAgo) {
    $user = verifiedAccount(730, $noticeDaysAgo);

    expect(fn () => app(AccountPurge::class)->delete($user))->toThrow(LogicException::class);
    expect(User::find($user->id))->not->toBeNull();
})->with(['aucun avis' => [null], 'avis de 29 jours' => [29]]);

test('🔴 garde-fou : un compte au last_seen_at nul n\'est jamais prévenu ni supprimé', function () {
    // Deux comptes vieux de presque 3 ans : un COALESCE(last_seen_at, created_at) les rendrait
    // l'un prévenable, l'autre supprimable.
    $neverNotified = verifiedAccount(null);
    $alreadyNotified = verifiedAccount(null, 400);
    foreach ([$neverNotified, $alreadyNotified] as $user) {
        $user->forceFill(['created_at' => daysAgo(1000)])->saveQuietly();
    }

    $this->artisan('accounts:purge')->assertSuccessful();

    Notification::assertNothingSent();
    expect(User::find($neverNotified->id))->not->toBeNull()
        ->and(User::find($alreadyNotified->id))->not->toBeNull();
    expect(fn () => app(AccountPurge::class)->delete($alreadyNotified->fresh()))->toThrow(LogicException::class);
});

test('la suppression passe par la porte unique : historique archivé, jetons et traces effacés', function () {
    $this->seed(PassportClientSeeder::class);
    $map = mandateMap();
    $user = mandatePlayer($map['cityA'])->user;
    Carbon::setTestNow(daysAgo(400));
    approvedMayor($user->characters()->first(), $map['cityA'], daysAgo(400)->toDateString());
    Carbon::setTestNow(PURGE_NOW);
    $user->createToken('vieux');
    DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'x', 'created_at' => now()]);
    $user->forceFill(['last_seen_at' => daysAgo(365), 'deletion_notice_sent_at' => daysAgo(30)])->saveQuietly();

    $this->artisan('accounts:purge')->assertSuccessful();

    expect(User::find($user->id))->toBeNull()
        ->and(OfficeHistoryArchive::count())->toBeGreaterThan(0)
        ->and(DB::table('oauth_access_tokens')->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->where('email', $user->email)->count())->toBe(0);
});

test('un compte dont un personnage tient un mandat en cours n\'est pas supprimé : signalé sur le tableau de bord', function () {
    $map = mandateMap();
    $character = mandatePlayer($map['cityA']);
    approvedMayor($character, $map['cityA'], daysAgo(2)->toDateString());
    $user = $character->user;
    $user->forceFill(['last_seen_at' => daysAgo(365), 'deletion_notice_sent_at' => daysAgo(30)])->saveQuietly();

    $this->artisan('accounts:purge')->expectsOutputToContain(__('accounts.command.actions.blocked'))->assertSuccessful();

    expect(User::find($user->id))->not->toBeNull()
        ->and(Cache::get(PurgeAccounts::BLOCKED_CACHE_KEY))->toBe([
            ['id' => $user->id, 'email' => $user->email, 'characters' => [$character->pseudo]],
        ]);
    $this->actingAs(mandateAdmin())->get('/dashboard')->assertOk()
        ->assertSee(__('accounts.dashboard.blocked_title'))
        ->assertSee($character->pseudo);
});

test('contrôle positif : sans compte bloqué, le tableau de bord ne dit rien', function () {
    $this->artisan('accounts:purge')->assertSuccessful();

    $this->actingAs(mandateAdmin())->get('/dashboard')->assertOk()
        ->assertDontSee(__('accounts.dashboard.blocked_title'));
});

// ─── Comptes jamais confirmés ──────────────────────────────────────────────────────────────

test('rappel à J+23, pas avant', function () {
    $due = unverifiedAccount(23);
    $early = unverifiedAccount(22);

    $this->artisan('accounts:purge')->assertSuccessful();

    Notification::assertSentTo($due, UnverifiedAccountReminder::class);
    Notification::assertNotSentTo($early, UnverifiedAccountReminder::class);
});

test('suppression à J+30 et au moins 7 jours après le rappel', function () {
    $due = unverifiedAccount(30, 7);
    $reminderTooRecent = unverifiedAccount(31, 6);

    $this->artisan('accounts:purge')->assertSuccessful();

    expect(User::find($due->id))->toBeNull()
        ->and(User::find($reminderTooRecent->id))->not->toBeNull();
});

test('Q3 : un compte non confirmé déjà ancien reçoit d\'abord son rappel, puis 7 jours pleins', function () {
    $old = unverifiedAccount(90);

    $this->artisan('accounts:purge')->assertSuccessful();
    expect(User::find($old->id))->not->toBeNull();
    Notification::assertSentTo($old, UnverifiedAccountReminder::class);

    Carbon::setTestNow(Carbon::parse(PURGE_NOW)->addDays(6));
    $this->artisan('accounts:purge')->assertSuccessful();
    expect(User::find($old->id))->not->toBeNull();

    Carbon::setTestNow(Carbon::parse(PURGE_NOW)->addDays(7));
    $this->artisan('accounts:purge')->assertSuccessful();
    expect(User::find($old->id))->toBeNull();
    Notification::assertSentToTimes($old, UnverifiedAccountReminder::class, 1);
});

test('Q4 : le rappel porte un lien de vérification valable jusqu\'à la suppression, et qui confirme', function () {
    $this->seed(PassportClientSeeder::class); // verifyEmail émet un jeton
    $user = unverifiedAccount(23);
    $this->artisan('accounts:purge')->assertSuccessful();

    $url = null;
    Notification::assertSentTo($user, UnverifiedAccountReminder::class, function ($notification) use ($user, &$url) {
        $url = $notification->verificationUrl($user);

        return $notification->deletionDate->toDateString() === daysAgo(23)->addDays(30)->toDateString();
    });

    // Le lien pointe vers le site des joueurs, qui rappelle l'API avec les mêmes paramètres.
    expect($url)->toStartWith(rtrim(config('app.frontend_url'), '/').'/verify-email?');
    parse_str(parse_url($url, PHP_URL_QUERY), $q);

    Carbon::setTestNow(Carbon::parse(PURGE_NOW)->addDays(6)); // bien au-delà des 60 minutes d'un lien d'inscription
    $this->getJson("/api/v1/auth/verify-email/{$q['id']}/{$q['hash']}?expires={$q['expires']}&signature={$q['signature']}")
        ->assertOk()->assertJsonPath('success', true);

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and($user->fresh()->deletion_notice_sent_at)->toBeNull();
});

// ─── Compte changé depuis le chargement de la liste ────────────────────────────────────────
// La purge charge sa liste puis traite les comptes un par un : chacun est relu avant d'être supprimé.

/** Ce qui peut arriver à un compte entre le chargement de la liste et son tour. */
function changeAccount(int $id, string $change): void
{
    $user = User::findOrFail($id);

    match ($change) {
        'retour' => LastSeen::record($user),
        'confirmation' => $user->markEmailAsVerified(),
        'avis renouvelé' => app(AccountPurge::class)->recordNotice($user),
        'suppression par le joueur' => app(AccountDeletion::class)->deleteUser($user, DeletionPath::Api),
    };
}

/** Un compte supprimable. Le non confirmé est assez ancien pour qu'une fois confirmé, seule la confirmation le protège. */
function purgeableAccount(string $state): User
{
    return $state === 'confirmé' ? verifiedAccount(400, 31) : unverifiedAccount(400, 40);
}

test('un compte qui a changé depuis son chargement n\'est pas supprimé', function (string $state, string $change) {
    $user = purgeableAccount($state);
    $loaded = User::findOrFail($user->id);

    changeAccount($user->id, $change);

    expect(fn () => app(AccountPurge::class)->delete($loaded))->toThrow(AccountNotPurgeable::class);
    expect(User::whereKey($user->id)->exists())->toBe($change !== 'suppression par le joueur');
})->with([
    'joueur confirmé revenu' => ['confirmé', 'retour'],
    'joueur jamais confirmé revenu' => ['jamais confirmé', 'retour'],
    'compte confirmé dans l\'intervalle' => ['jamais confirmé', 'confirmation'],
    'avis renouvelé, trop récent' => ['confirmé', 'avis renouvelé'],
    'compte déjà supprimé par le joueur' => ['confirmé', 'suppression par le joueur'],
]);

test('pendant le passage, le compte qui change est gardé et les suivants sont traités', function (string $state, string $change) {
    $first = purgeableAccount($state);
    $second = purgeableAccount($state);
    $third = purgeableAccount($state);
    User::deleting(function (User $deleted) use ($first, $second, $change) {
        if ($deleted->id === $first->id) {
            changeAccount($second->id, $change);
        }
    });

    $this->artisan('accounts:purge')
        ->expectsOutputToContain(__('accounts.command.actions.kept'))
        ->expectsOutputToContain(__('accounts.command.summary', ['remind' => 0, 'notify' => 0, 'delete' => 2, 'blocked' => 0, 'failed' => 0, 'kept' => 1]))
        ->assertSuccessful();

    expect(User::find($first->id))->toBeNull()
        ->and(User::find($second->id))->not->toBeNull()
        ->and(User::find($third->id))->toBeNull();
})->with([
    'retour du joueur' => ['confirmé', 'retour'],
    'confirmation du compte' => ['jamais confirmé', 'confirmation'],
]);

// ─── Simulation, échecs, configuration ─────────────────────────────────────────────────────

test('--dry-run liste sans rien envoyer, écrire ni supprimer', function () {
    $toDelete = verifiedAccount(365, 30);
    $toNotify = verifiedAccount(335);

    $this->artisan('accounts:purge', ['--dry-run' => true])
        ->expectsOutputToContain(__('accounts.command.dry_run'))
        ->assertSuccessful();

    Notification::assertNothingSent();
    expect(User::find($toDelete->id))->not->toBeNull()
        ->and($toNotify->fresh()->deletion_notice_sent_at)->toBeNull();
});

test('accounts.enforce = false impose la simulation, même sans --dry-run', function () {
    config(['accounts.enforce' => false]);
    $toDelete = unverifiedAccount(30, 7);
    $toRemind = unverifiedAccount(23);

    $this->artisan('accounts:purge')
        ->expectsOutputToContain(__('accounts.command.not_enforced'))
        ->assertSuccessful();

    Notification::assertNothingSent();
    expect(User::find($toDelete->id))->not->toBeNull()
        ->and($toRemind->fresh()->deletion_notice_sent_at)->toBeNull();
});

test('la purge n\'est active que si le journal de la politique porte une entrée substantielle', function () {
    // Le texte doit annoncer la règle avant qu'elle s'applique (brief §6) ; activée le 04/10/2026
    // avec l'entrée « 2026-10-04-comptes-inactifs » (front #79 en ligne).
    $enforced = (require config_path('accounts.php'))['enforce'];
    $substantial = collect((new PolicyChangelog)->all())->where('substantial', true);

    expect($enforced)->toBeTrue()
        ->and($substantial->keys()->all())->toContain('2026-10-04-comptes-inactifs');
});

test('un avis qui n\'est pas parti n\'est pas enregistré : pas de suppression possible sur lui', function () {
    config(['mail.default' => 'array']);
    Notification::swap(new ChannelManager(app())); // vrai envoi : le faux de beforeEach ne lève jamais
    $user = verifiedAccount(335);
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('SMTP refusé'));

    $this->artisan('accounts:purge')->assertFailed();

    expect($user->fresh()->deletion_notice_sent_at)->toBeNull();
});

test('les durées viennent de config/accounts.php', function () {
    config(['accounts.inactivity_days' => 100, 'accounts.inactivity_notice_days' => 10]);
    $user = verifiedAccount(90);

    $this->artisan('accounts:purge')->assertSuccessful();

    Notification::assertSentTo($user, InactiveAccountNotice::class);
});

test('chaque passage réussi est enregistré pour l\'alerte du planificateur', function () {
    $this->artisan('accounts:purge')->assertSuccessful();

    expect(MandateHeartbeat::lastSuccess('accounts'))->not->toBeNull()
        ->and(__('mandates.scheduler.tasks.accounts'))->not->toBe('mandates.scheduler.tasks.accounts');
});

// ─── Les emails ────────────────────────────────────────────────────────────────────────────

test('les deux emails sont bilingues, français d\'abord, sans clé brute', function (string $type) {
    $user = $type === 'inactive' ? verifiedAccount(335) : unverifiedAccount(23);
    $notification = $type === 'inactive'
        ? new InactiveAccountNotice($user->last_seen_at, daysAgo(-30))
        : new UnverifiedAccountReminder(daysAgo(-7));

    $html = $notification->toMail($user)->render()->toHtml();

    expect($html)->toContain('Bonjour')->toContain('Hello')
        ->toContain(daysAgo(-($type === 'inactive' ? 30 : 7))->format('d/m/Y'))
        ->not->toContain('accounts.');
    expect(strpos($html, 'Bonjour'))->toBeLessThan(strpos($html, 'Hello'));
})->with(['inactive', 'unverified']);

test('chaque clé des emails existe en français ET en anglais', function () {
    $keys = fn (string $locale) => array_keys(Arr::dot((require lang_path("{$locale}/accounts.php"))['email']));

    expect($keys('en'))->toBe($keys('fr'));
});

// ─── Configuration absente : incident du 04/10/2026 ───────────────────────────────────────────

test('🔴 config absente (cache périmé) : la purge ne fait RIEN — ni avis, ni suppression, ni heartbeat', function (?array $overrides) {
    // null = fichier absent du cache ; sinon la vraie config avec des valeurs cassées.
    config(['accounts' => $overrides === null ? [] : array_replace(require config_path('accounts.php'), ['enforce' => true], $overrides)]);
    $active = verifiedAccount(0);
    $toDelete = unverifiedAccount(30, 7);

    $this->artisan('accounts:purge')->assertFailed();

    Notification::assertNothingSent();
    expect(User::find($toDelete->id))->not->toBeNull()
        ->and($active->fresh()->deletion_notice_sent_at)->toBeNull()
        ->and(MandateHeartbeat::lastSuccess('accounts'))->toBeNull();
})->with([
    'fichier absent du cache' => [null],
    'enforce non booléen' => [['enforce' => null]],
    'une durée à 0' => [['inactivity_days' => 0]],
    'préavis plus long que l\'inactivité' => [['inactivity_notice_days' => 400]],
]);

test('🔴 config absente : la suppression elle-même refuse, quel que soit l\'appelant', function () {
    $user = verifiedAccount(730, 400);
    config(['accounts' => []]);

    expect(fn () => app(AccountPurge::class)->delete($user))->toThrow(RuntimeException::class);
    expect(User::find($user->id))->not->toBeNull();
});

// ─── Dates, avis enregistré, bornes de la configuration (mutation, 06/12/2026) ───────────────────
// Ces tests tiennent ce que la suite ne regardait pas directement : la date de suppression annoncée dans les emails,
// l'enregistrement d'un avis, et chaque borne de la validation de la configuration.

/** La vraie configuration, avec quelques valeurs cassées. */
function accountsConfig(array $overrides = []): void
{
    config(['accounts' => array_replace(require config_path('accounts.php'), ['enforce' => true], $overrides)]);
}

test('la date de suppression annoncée d\'un compte vérifié : fin de l\'inactivité, ou préavis plein si elle est déjà passée', function (int $lastSeenDaysAgo, int $daysFromNow) {
    $user = verifiedAccount($lastSeenDaysAgo);

    expect(app(AccountPurge::class)->deletionDate($user)->toDateString())
        ->toBe(Carbon::parse(PURGE_NOW)->addDays($daysFromNow)->toDateString());
})->with([
    'encore 265 jours d\'inactivité à courir' => [100, 265],
    'inactivité déjà dépassée : 30 jours de préavis' => [400, 30],
    'tout juste dépassée' => [365, 30],
]);

test('la date de suppression annoncée d\'un compte jamais confirmé : J+30, ou 7 jours pleins après le rappel', function (int $createdDaysAgo, int $daysFromNow) {
    $user = unverifiedAccount($createdDaysAgo);

    expect(app(AccountPurge::class)->deletionDate($user)->toDateString())
        ->toBe(Carbon::parse(PURGE_NOW)->addDays($daysFromNow)->toDateString());
})->with([
    'créé il y a 5 jours' => [5, 25],
    'J+23, rappel du jour' => [23, 7],
    'déjà au-delà de J+30' => [90, 7],
]);

test('un avis enregistré garde le compte propre : rien de « modifié » à enregistrer, updated_at intact', function () {
    $user = verifiedAccount(335);
    $updatedAt = $user->fresh()->updated_at->toDateTimeString();
    Carbon::setTestNow(Carbon::parse(PURGE_NOW)->addHour());

    app(AccountPurge::class)->recordNotice($user);

    expect($user->isDirty())->toBeFalse()
        ->and($user->deletion_notice_sent_at->toDateTimeString())->toBe(Carbon::parse(PURGE_NOW)->addHour()->toDateTimeString())
        ->and($user->fresh()->deletion_notice_sent_at->toDateTimeString())->toBe(Carbon::parse(PURGE_NOW)->addHour()->toDateTimeString())
        ->and($user->fresh()->updated_at->toDateTimeString())->toBe($updatedAt);
});

test('la configuration vraie passe la vérification', function () {
    accountsConfig();

    expect(app(AccountPurge::class)->assertConfigured())->toBeNull(); // une exception levée ferait échouer le test
});

test('🔴 chaque durée absente est refusée, et le message nomme la PREMIÈRE durée en défaut', function (string $key) {
    // La dernière durée n'est contrôlée que par cette boucle : la casser aussi force le message à nommer la première, donc à prouver
    // que chaque durée de la liste est bien lue, dans l'ordre.
    accountsConfig([$key => null, 'unverified_min_notice_days' => null]);

    expect(fn () => app(AccountPurge::class)->assertConfigured())->toThrow(RuntimeException::class, "accounts.{$key}");
})->with(['inactivity_days', 'inactivity_notice_days', 'unverified_days', 'unverified_reminder_after_days', 'unverified_min_notice_days']);

test('🔴 une durée à 0, négative ou écrite en texte est refusée ; 1 jour est accepté', function (mixed $value, bool $accepted) {
    // `unverified_min_notice_days` n'entre dans aucune comparaison d'ordre : seule sa propre validation la juge.
    accountsConfig(['unverified_min_notice_days' => $value]);
    $purge = app(AccountPurge::class);

    if ($accepted) {
        expect($purge->assertConfigured())->toBeNull(); // une exception levée ferait échouer le test
    } else {
        expect(fn () => $purge->assertConfigured())->toThrow(RuntimeException::class, 'accounts.unverified_min_notice_days');
    }
})->with([
    'zéro' => [0, false],
    'négative' => [-1, false],
    'un texte, tel qu\'un .env mal lu le donnerait' => ['7', false],
    'un nombre à virgule' => [7.5, false],
    'un seul jour' => [1, true],
]);

test('🔴 « enforce » qui n\'est pas un booléen arrête la purge, et le message le nomme', function (mixed $value) {
    accountsConfig(['enforce' => $value]);

    expect(fn () => app(AccountPurge::class)->assertConfigured())->toThrow(RuntimeException::class, 'accounts.enforce');
})->with(['absent' => [null], 'texte' => ['true'], 'entier' => [1]]);

test('🔴 l\'ordre des durées est strict : un préavis ou un rappel aussi long que la durée elle-même est refusé', function (array $overrides) {
    accountsConfig($overrides);

    expect(fn () => app(AccountPurge::class)->assertConfigured())->toThrow(RuntimeException::class, 'accounts.*_days (ordre)');
})->with([
    'préavis égal à l\'inactivité' => [['inactivity_days' => 30, 'inactivity_notice_days' => 30]],
    'préavis plus long que l\'inactivité' => [['inactivity_notice_days' => 366]],
    'rappel égal à la limite des non confirmés' => [['unverified_days' => 23, 'unverified_reminder_after_days' => 23]],
    'rappel après la limite des non confirmés' => [['unverified_reminder_after_days' => 31]],
]);

test('un préavis ou un rappel d\'un jour de moins que la durée est accepté', function () {
    accountsConfig(['inactivity_days' => 31, 'inactivity_notice_days' => 30, 'unverified_days' => 24, 'unverified_reminder_after_days' => 23]);

    expect(app(AccountPurge::class)->assertConfigured())->toBeNull(); // une exception levée ferait échouer le test
});

// ─── Avis : le compte est relu avant l'envoi, puis avant l'enregistrement ──────────────────────
// SQLite ignore le verrou : ces tests prouvent la relecture, pas le verrou (essayé à la main sur MariaDB).

/** Un compte à aviser au passage : préavis d'inactivité ou rappel de confirmation. */
function noticeableAccount(string $state): User
{
    return $state === 'confirmé' ? verifiedAccount(340) : unverifiedAccount(25);
}

/** Vrai envoi (le faux de beforeEach ne lève aucun événement) : $while s'exécute pendant l'envoi de chaque avis. */
function whenNoticeIsSending(Closure $while): void
{
    config(['mail.default' => 'array']);
    Notification::swap(new ChannelManager(app()));
    Event::listen(NotificationSending::class, function (NotificationSending $event) use ($while) {
        $while($event->notifiable); // rien à rendre : un retour annulerait l'envoi
    });
}

test('pendant le passage, un compte qui change avant son tour ne reçoit ni email ni avis enregistré', function (string $state, string $change) {
    $first = noticeableAccount($state);
    $second = noticeableAccount($state);
    $third = noticeableAccount($state);
    $sent = [];
    whenNoticeIsSending(function (User $to) use (&$sent, $first, $second, $change) {
        $sent[] = $to->id;
        if ($to->id === $first->id) {
            changeAccount($second->id, $change);
        }
    });

    expect(Artisan::call('accounts:purge'))->toBe(0);

    expect($sent)->toBe([$first->id, $third->id])
        ->and(User::find($second->id)?->deletion_notice_sent_at)->toBeNull()
        ->and($third->fresh()->deletion_notice_sent_at)->not->toBeNull()
        ->and(Artisan::output())->toContain(__('accounts.command.actions.kept'));
})->with([
    'retour du joueur' => ['confirmé', 'retour'],
    'retour d\'un joueur non confirmé' => ['jamais confirmé', 'retour'],
    'confirmation du compte' => ['jamais confirmé', 'confirmation'],
    'suppression par le joueur' => ['confirmé', 'suppression par le joueur'],
]);

test('un compte qui change pendant l\'envoi de son avis n\'a aucun avis enregistré', function (string $state, string $change) {
    $user = noticeableAccount($state);
    $sent = 0;
    whenNoticeIsSending(function () use (&$sent, $user, $change) {
        $sent++;
        changeAccount($user->id, $change);
    });

    expect(Artisan::call('accounts:purge'))->toBe(0);

    expect($sent)->toBe(1) // l'email est parti : il ne se rattrape pas
        ->and($user->fresh()->deletion_notice_sent_at)->toBeNull()
        ->and(Artisan::output())->toContain(__('accounts.command.detail_sent_not_recorded'));
})->with([
    'retour du joueur' => ['confirmé', 'retour'],
    'retour d\'un joueur non confirmé' => ['jamais confirmé', 'retour'],
    'confirmation du compte' => ['jamais confirmé', 'confirmation'],
]);

<?php

use App\Models\Role;
use App\Models\SiteAnnouncement;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Annonces de maintenance relayées sur Discord (05/12/2026)
|--------------------------------------------------------------------------
| « Maintenant » vaut le 05/12/2026 à 10:00 UTC (11:00 à Paris). La maintenance d'essai va de 10:10 à 10:40 UTC.
| Aucun envoi réel : Http::fake, et toute requête non simulée fait échouer le test.
*/

const DISCORD_TEST_HOOK = 'https://discord.test/api/webhooks/essai/adresse-a-ne-pas-journaliser';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-05 10:00:00', 'UTC'));
    config(['services.discord_tech.webhook_url' => DISCORD_TEST_HOOK]);
    Http::preventStrayRequests();
    officeClosed(false);
    $this->logs = [];
    Log::listen(function ($entry) {
        $this->logs[] = $entry->level.' '.$entry->message.' '.json_encode($entry->context, JSON_UNESCAPED_UNICODE);
    });
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Simule l'état de maintenance sans écrire le vrai fichier `storage/framework/down`. */
function officeClosed(bool $closed): void
{
    app()->instance(MaintenanceMode::class, new class($closed) implements MaintenanceMode
    {
        public function __construct(private bool $closed) {}

        public function activate(array $payload): void {}

        public function deactivate(): void {}

        public function active(): bool
        {
            return $this->closed;
        }

        public function data(): array
        {
            return [];
        }
    });
}

function plannedMaintenance(array $attributes = []): SiteAnnouncement
{
    return SiteAnnouncement::create(array_merge([
        'message_fr' => 'Maintenance prévue {quand}.',
        'message_en' => 'Maintenance planned {when}.',
        'schedule_type' => SiteAnnouncement::EXACT,
        'maintenance_starts_at' => Carbon::parse('2026-12-05 10:10:00', 'UTC'),
        'maintenance_ends_at' => Carbon::parse('2026-12-05 10:40:00', 'UTC'),
        'visible_from' => Carbon::now()->subHour(),
        'is_active' => true,
    ], $attributes));
}

/** Un passage de la tâche à l'heure UTC donnée du jour d'essai. */
function notifyAt(string $time): void
{
    Carbon::setTestNow(Carbon::parse("2026-12-05 {$time}", 'UTC'));
    expect(Artisan::call('announcements:notify'))->toBe(0);
}

/** @return list<string> les textes envoyés à Discord */
function discordMessages(): array
{
    return Http::recorded()->map(fn (array $pair) => $pair[0]['content'])->values()->all();
}

function discordAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

/** Formulaire d'administration, heures de Paris. */
function announcementForm(string $start, ?string $end): array
{
    return [
        'message_fr' => 'Maintenance prévue {quand}.',
        'message_en' => 'Maintenance planned {when}.',
        'schedule_type' => 'exact',
        'exact_starts_at' => $start,
        'exact_ends_at' => $end,
    ];
}

test('le début puis la fin partent à l\'heure prévue, une seule fois chacun', function () {
    Http::fake(['discord.test/*' => Http::response('', 204)]);
    plannedMaintenance();

    notifyAt('10:09:00');
    Http::assertNothingSent();

    notifyAt('10:10:00');
    notifyAt('10:11:00');
    expect(discordMessages())->toHaveCount(1)
        ->and(discordMessages()[0])->toBe("🔒 L'Office ferme ses portes.\nMaintenance prévue le 5 décembre de 11 h 10 à 11 h 40.");
    Http::assertSent(fn ($request) => $request['allowed_mentions'] === ['parse' => []]);

    notifyAt('10:39:00');
    notifyAt('10:40:00');
    notifyAt('10:41:00');
    expect(discordMessages())->toHaveCount(2)
        ->and(discordMessages()[1])->toBe('🔓 L\'Office rouvre ses portes.');
});

test('sans heure de fin, pas de message de fin', function () {
    Http::fake(['discord.test/*' => Http::response('', 204)]);
    plannedMaintenance(['maintenance_ends_at' => null]);

    notifyAt('10:10:00');
    notifyAt('12:00:00');

    expect(discordMessages())->toHaveCount(1);
});

test('annonce retirée, en période, sans date ou supprimée : aucun message', function () {
    Http::fake();
    plannedMaintenance(['is_active' => false]);
    plannedMaintenance(['schedule_type' => SiteAnnouncement::PERIOD]);
    plannedMaintenance(['schedule_type' => null, 'maintenance_starts_at' => null, 'maintenance_ends_at' => null]);
    plannedMaintenance()->delete();

    notifyAt('10:10:00');
    notifyAt('10:40:00');

    Http::assertNothingSent();
});

test('une annonce invisible des joueurs est signalée quand même', function () {
    Http::fake(['discord.test/*' => Http::response('', 204)]);
    plannedMaintenance(['visible_from' => Carbon::parse('2036-01-01', 'UTC')]);

    notifyAt('10:10:00');
    notifyAt('10:40:00');

    expect(discordMessages())->toHaveCount(2);
    $this->getJson('/api/v1/announcements/current')->assertOk()->assertJsonPath('announcement', null);
});

test('une heure de début modifiée avant l\'envoi est prise en compte', function () {
    Http::fake(['discord.test/*' => Http::response('', 204)]);
    $announcement = plannedMaintenance();

    $this->actingAs(discordAdmin())
        ->put(route('announcements.update', $announcement), announcementForm('2026-12-05T11:20', '2026-12-05T11:40'))
        ->assertSessionHasNoErrors();

    notifyAt('10:10:00');
    Http::assertNothingSent();
    notifyAt('10:20:00');
    expect(discordMessages())->toHaveCount(1);
});

test('un message en retard de plus de 30 minutes ne part jamais, sans bruit', function () {
    Http::fake();
    plannedMaintenance(['maintenance_ends_at' => null]);

    notifyAt('10:40:01');

    Http::assertNothingSent();
    expect($this->logs)->toBe([]);
});

test('après l\'heure de fin, ni fermeture ni réouverture ne sont annoncées', function () {
    Http::fake();
    plannedMaintenance(['maintenance_ends_at' => Carbon::parse('2026-12-05 10:15:00', 'UTC')]);

    notifyAt('10:16:00');

    Http::assertNothingSent();
});

test('variable absente : rien n\'est envoyé, une seule ligne de journal, puis envoi si elle arrive à temps', function () {
    Http::fake(['discord.test/*' => Http::response('', 204)]);
    config(['services.discord_tech.webhook_url' => '']);
    plannedMaintenance();

    notifyAt('10:10:00');
    notifyAt('10:11:00');
    notifyAt('10:12:00');
    Http::assertNothingSent();
    expect($this->logs)->toHaveCount(1)->and($this->logs[0])->toStartWith('error ')->toContain('absente');

    config(['services.discord_tech.webhook_url' => DISCORD_TEST_HOOK]);
    notifyAt('10:13:00');
    expect(discordMessages())->toHaveCount(1);
});

test('Discord en erreur : nouvel essai au passage suivant, sans l\'adresse dans le journal', function () {
    Http::fake(['discord.test/*' => Http::sequence()->push('', 500)->push('', 204)]);
    $announcement = plannedMaintenance();

    notifyAt('10:10:00');
    expect($announcement->refresh()->start_notified_at)->toBeNull();
    notifyAt('10:11:00');
    notifyAt('10:12:00');

    expect($announcement->refresh()->start_notified_at)->not->toBeNull()
        ->and(Http::recorded())->toHaveCount(2)
        ->and($this->logs)->toHaveCount(1)
        ->and(implode(' ', $this->logs))->toContain('500')->not->toContain('adresse-a-ne-pas-journaliser');
});

test('Discord injoignable : abandon après 30 minutes, journalisé une fois, et pas de message de fin', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28 pour '.DISCORD_TEST_HOOK));
    plannedMaintenance();

    notifyAt('10:10:00');
    notifyAt('10:25:00');
    notifyAt('10:41:00');
    notifyAt('10:42:00');

    expect($this->logs)->toHaveCount(2)
        ->and($this->logs[0])->toContain('ConnectionException')
        ->and($this->logs[1])->toContain('abandonnée')
        ->and(implode(' ', $this->logs))->not->toContain('adresse-a-ne-pas-journaliser')->not->toContain('discord.test')
        ->and(SiteAnnouncement::first()->end_notified_at)->toBeNull();
});

test('Office encore fermé à l\'heure de fin : le message attend la réouverture', function () {
    Http::fake(['discord.test/*' => Http::response('', 204)]);
    plannedMaintenance();
    notifyAt('10:10:00');

    officeClosed(true);
    notifyAt('10:40:00');
    notifyAt('12:00:00');
    expect(discordMessages())->toHaveCount(1);

    officeClosed(false);
    notifyAt('13:00:00');
    notifyAt('13:01:00');
    expect(discordMessages())->toHaveCount(2);
});

test('Office fermé plus de 6 heures après la fin : abandon journalisé, rien à la réouverture', function () {
    Http::fake(['discord.test/*' => Http::response('', 204)]);
    plannedMaintenance();
    notifyAt('10:10:00');

    officeClosed(true);
    notifyAt('10:40:00');
    notifyAt('16:41:00');
    officeClosed(false);
    notifyAt('16:42:00');

    expect(discordMessages())->toHaveCount(1)
        ->and($this->logs)->toHaveCount(1)
        ->and($this->logs[0])->toContain('toujours en maintenance');
});

test('après la réouverture, un envoi échoué est retenté', function () {
    Http::fake(['discord.test/*' => Http::sequence()->push('', 204)->push('', 500)->push('', 204)]);
    $announcement = plannedMaintenance();
    notifyAt('10:10:00');
    officeClosed(true);
    notifyAt('10:40:00');
    officeClosed(false);

    notifyAt('12:00:00');
    notifyAt('12:01:00');

    expect($announcement->refresh()->end_notified_at)->not->toBeNull()->and(Http::recorded())->toHaveCount(3);
});

test('la tâche passe chaque minute, sans chevauchement, y compris pendant la maintenance', function () {
    Http::fake(['discord.test/*' => Http::response('', 204)]);
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'announcements:notify'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->evenInMaintenanceMode)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(5);

    officeClosed(true);
    plannedMaintenance();
    notifyAt('10:10:00');
    expect(discordMessages())->toHaveCount(1);
});

test('reprogrammer vers le futur réarme les messages ; réenregistrer sans changer les heures ne renvoie rien', function () {
    Http::fake(['discord.test/*' => Http::response('', 204)]);
    $announcement = plannedMaintenance();
    $admin = discordAdmin();
    $save = function (string $start, string $end) use ($announcement, $admin) {
        $this->actingAs($admin)->put(route('announcements.update', $announcement), announcementForm($start, $end))
            ->assertSessionHasNoErrors();
    };
    notifyAt('10:10:00');
    notifyAt('10:40:00');

    // Heures inchangées (11:10 → 11:40 à Paris), puis déplacées dans le passé : rien ne repart.
    Carbon::setTestNow(Carbon::parse('2026-12-05 10:20:00', 'UTC'));
    $save('2026-12-05T11:10', '2026-12-05T11:40');
    notifyAt('10:41:00');
    $save('2026-12-05T11:12', '2026-12-05T11:30');
    notifyAt('10:42:00');
    expect(discordMessages())->toHaveCount(2);

    // Fin prolongée : un second message de réouverture.
    $save('2026-12-05T11:12', '2026-12-05T11:50');
    notifyAt('10:50:00');
    expect(discordMessages())->toHaveCount(3)->and(discordMessages()[2])->toStartWith('🔓');

    // Tout reprogrammé : les deux repartent.
    $save('2026-12-05T13:00', '2026-12-05T13:10');
    notifyAt('12:00:00');
    notifyAt('12:10:00');
    expect(discordMessages())->toHaveCount(5)->and(discordMessages()[3])->toStartWith('🔒');
});

test('une annonce déjà passée, réutilisée pour une maintenance qui commence maintenant, envoie de nouveau ses DEUX messages', function () {
    // Corrections du contrôleur, lot 4 (constat G01) : la fermeture ne partait pas, la réouverture partait seule.
    Http::fake(['discord.test/*' => Http::response('', 204)]);
    $announcement = plannedMaintenance();
    $admin = discordAdmin();
    notifyAt('10:10:00');
    notifyAt('10:40:00');
    expect(discordMessages())->toHaveCount(2);

    // Une semaine plus tard, à 14:00:30 (Paris), l'administrateur saisit début 14:00 et fin 15:00 : le début n'est pas futur.
    Carbon::setTestNow(Carbon::parse('2026-12-12 13:00:30', 'UTC'));
    $this->actingAs($admin)->put(route('announcements.update', $announcement), announcementForm('2026-12-12T14:00', '2026-12-12T15:00'))
        ->assertSessionHasNoErrors();

    Carbon::setTestNow(Carbon::parse('2026-12-12 13:01:00', 'UTC'));
    expect(Artisan::call('announcements:notify'))->toBe(0);
    Carbon::setTestNow(Carbon::parse('2026-12-12 14:00:00', 'UTC'));
    expect(Artisan::call('announcements:notify'))->toBe(0);

    expect(discordMessages())->toHaveCount(4)
        ->and(discordMessages()[2])->toStartWith('🔒')
        ->and(discordMessages()[3])->toStartWith('🔓');
});

test('une prolongation en cours de maintenance ne renvoie pas la fermeture, même si le début est corrigé', function () {
    Http::fake(['discord.test/*' => Http::response('', 204)]);
    $announcement = plannedMaintenance();
    $admin = discordAdmin();
    notifyAt('10:10:00');

    // Maintenance en cours (fin pas encore signalée) : début corrigé dans le passé, fin repoussée.
    Carbon::setTestNow(Carbon::parse('2026-12-05 10:20:00', 'UTC'));
    $this->actingAs($admin)->put(route('announcements.update', $announcement), announcementForm('2026-12-05T11:05', '2026-12-05T11:50'))
        ->assertSessionHasNoErrors();
    notifyAt('10:21:00');
    notifyAt('10:50:00');

    expect(discordMessages())->toHaveCount(2)->and(discordMessages()[1])->toStartWith('🔓');
});

test('avant la migration, la tâche se tait', function () {
    Http::fake();
    plannedMaintenance();
    Schema::table('site_announcements', fn ($table) => $table->dropColumn('end_notified_at'));

    notifyAt('10:10:00');

    Http::assertNothingSent();
});

test('la commande d\'essai envoie un message, et ne montre jamais l\'adresse', function () {
    Http::fake(['discord.test/*' => Http::sequence()->push('', 204)->push('', 404)]);

    $this->artisan('announcements:discord-test')->expectsOutputToContain('envoyé')->assertExitCode(0);
    expect(discordMessages()[0])->toStartWith('🧪');

    expect(Artisan::call('announcements:discord-test'))->toBe(1)
        ->and(Artisan::output())->toContain('404')->not->toContain('discord.test');

    config(['services.discord_tech.webhook_url' => null]);
    expect(Artisan::call('announcements:discord-test'))->toBe(1)
        ->and(Artisan::output())->toContain('absente');
});

test('le formulaire dit que sans heure de fin il n\'y a pas de message de fin', function () {
    $this->actingAs(discordAdmin())->get(route('announcements.index'))
        ->assertOk()->assertSee('Sans heure de fin, pas de message de fin.');
});

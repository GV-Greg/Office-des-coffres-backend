<?php

use App\Models\Character;
use App\Models\User;
use App\Services\AccountDeletion;
use App\Services\AccountPurge;
use App\Support\DeletionPath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Passport\Passport;

/*
|--------------------------------------------------------------------------
| Journal d'audit des suppressions de compte (/legal/privacy §5)
|--------------------------------------------------------------------------
| Une ligne par suppression, par toutes les voies, écrite quel que soit LOG_LEVEL :
| « compte n° <id> supprimé » et la voie. Aucune adresse, aucun nom.
*/

beforeEach(function () {
    $this->logDir = sys_get_temp_dir().'/odc-audit-'.uniqid();
    mkdir($this->logDir);
    config(['logging.channels.audit.path' => $this->logDir.'/audit.log']);
});

afterEach(function () {
    array_map('unlink', array_filter(glob($this->logDir.'/*') ?: [], 'is_file'));
    rmdir($this->logDir);
});

function auditLines(string $dir): array
{
    $files = glob($dir.'/audit-*.log') ?: [];

    return collect($files)
        ->flatMap(fn (string $file) => file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))
        ->values()
        ->all();
}

function deletableUser(array $attributes = []): User
{
    $user = User::factory()->create($attributes + ['email' => 'efface@example.org']);
    Character::factory()->create(['user_id' => $user->id, 'city_id' => null, 'pseudo' => 'Aldegonde']);

    return $user;
}

function expectOneAuditLine(string $dir, int $id, string $path): void
{
    $lines = auditLines($dir);

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toMatch('/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] \w+\.INFO: /')
        ->and($lines[0])->toContain("compte n° {$id} supprimé {\"voie\":\"{$path}\"}")
        ->and($lines[0])->not->toContain('efface@example.org')
        ->and($lines[0])->not->toContain('Aldegonde');
}

test('suppression par l\'API : une ligne, voie « api »', function () {
    $user = deletableUser();
    Passport::actingAs($user);

    $this->deleteJson('/api/v1/auth/account', ['password' => 'password'])->assertNoContent();

    expectOneAuditLine($this->logDir, $user->id, 'api');
});

test('suppression depuis le panneau : une ligne, voie « panneau »', function () {
    $user = deletableUser();

    $this->actingAs(mandateAdmin())->delete(route('users.destroy', $user))->assertRedirect();

    expect(User::find($user->id))->toBeNull();
    expectOneAuditLine($this->logDir, $user->id, 'panneau');
});

test('suppression depuis le profil web : une ligne, voie « profil »', function () {
    $user = deletableUser();

    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect('/');

    expect(User::find($user->id))->toBeNull();
    expectOneAuditLine($this->logDir, $user->id, 'profil');
});

test('suppression par la purge : une ligne, voie « purge »', function () {
    $user = deletableUser();
    // Compte confirmé, inactif depuis plus d'un an et averti il y a plus de 30 jours.
    DB::table('users')->where('id', $user->id)->update([
        'email_verified_at' => Carbon::now()->subYears(2),
        'last_seen_at' => Carbon::now()->subYears(2),
        'deletion_notice_sent_at' => Carbon::now()->subDays(40),
    ]);

    app(AccountPurge::class)->delete($user->fresh());

    expectOneAuditLine($this->logDir, $user->id, 'purge');
});

test('le journal d\'audit est écrit même quand LOG_LEVEL ne garde que les erreurs graves', function () {
    config(['logging.channels.daily.level' => 'emergency', 'logging.channels.stack.level' => 'emergency']);
    $user = deletableUser();

    app(AccountDeletion::class)->deleteUser($user, DeletionPath::Api);

    expect(config('logging.channels.audit.level'))->toBe('info')
        ->and(auditLines($this->logDir))->toHaveCount(1);
});

test('une écriture d\'audit refusée ne défait pas la suppression : l\'échec est signalé au journal technique', function () {
    // Le « dossier » du journal est un fichier ordinaire : l'écriture échoue.
    file_put_contents($this->logDir.'/fichier', 'x');
    config(['logging.channels.audit.path' => $this->logDir.'/fichier/audit.log']);
    Exceptions::fake();
    $user = deletableUser();

    app(AccountDeletion::class)->deleteUser($user, DeletionPath::Api);

    expect(User::find($user->id))->toBeNull();
    Exceptions::assertReported(UnexpectedValueException::class);
});

test('une suppression annulée ne laisse aucune ligne', function () {
    $user = deletableUser();
    User::deleting(fn () => throw new RuntimeException('suppression refusée'));

    expect(fn () => app(AccountDeletion::class)->deleteUser($user, DeletionPath::Api))
        ->toThrow(RuntimeException::class);

    expect(auditLines($this->logDir))->toBe([])
        ->and(User::find($user->id))->not->toBeNull();
});

<?php

use App\Models\Character;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/*
|--------------------------------------------------------------------------
| GET auth/account/export — export art. 20 RGPD
|--------------------------------------------------------------------------
*/

describe('GET auth/account/export', function () {

    it('renvoie 401 sans authentification', function () {
        $this->getJson('/api/v1/auth/account/export')
            ->assertUnauthorized();
    });

    it('exporte un compte avec 2 personnages et leurs résidences', function () {
        $map  = mandateMap();
        $user = User::factory()->create();

        Character::factory()->create([
            'user_id'    => $user->id,
            'city_id'    => $map['cityA']->id,
            'pseudo'     => 'Aldric',
            'is_validated' => true,
            'pending_residence_change' => false,
        ]);
        Character::factory()->create([
            'user_id'    => $user->id,
            'city_id'    => $map['cityB']->id,
            'pseudo'     => 'Beatrix',
            'is_validated' => false,
            'pending_residence_change' => true,
        ]);

        Passport::actingAs($user);
        $data = $this->getJson('/api/v1/auth/account/export')
            ->assertOk()
            ->json();

        expect($data['account']['email'])->toBe($user->email);
        expect($data['characters'])->toHaveCount(2);

        $aldric = collect($data['characters'])->firstWhere('pseudo', 'Aldric');
        expect($aldric['residence']['city'])->toBe('Arras');
        expect($aldric['residence']['province'])->toBe('Artois');
        expect($aldric['residence']['kingdom'])->toBe('Royaume');
        expect($aldric['is_validated'])->toBeTrue();

        $beatrix = collect($data['characters'])->firstWhere('pseudo', 'Beatrix');
        expect($beatrix['residence']['city'])->toBe('Bourges');
        expect($beatrix['is_validated'])->toBeFalse();
        expect($beatrix['pending_residence_change'])->toBeTrue();
    });

    it('ne fuit aucun identifiant interne ni secret', function () {
        $user = User::factory()->create();
        Character::factory()->create(['user_id' => $user->id, 'city_id' => null]);

        Passport::actingAs($user);
        $json = $this->getJson('/api/v1/auth/account/export')
            ->assertOk()
            ->getContent();

        $allKeys = collectJsonKeys(json_decode($json, true));

        expect($allKeys)->not()->toContain('password');
        expect($allKeys)->not()->toContain('remember_token');
        expect($allKeys)->not()->toContain('id');
        expect($allKeys)->not()->toContain('user_id');
        expect($allKeys)->not()->toContain('character_id');
        expect($allKeys)->not()->toContain('city_id');
    });

    it('isole les données : aucun personnage d\'un autre compte ne fuite', function () {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        Character::factory()->create(['user_id' => $user1->id, 'city_id' => null, 'pseudo' => 'AliceA']);
        Character::factory()->create(['user_id' => $user2->id, 'city_id' => null, 'pseudo' => 'BobB']);

        Passport::actingAs($user1);
        $json = $this->getJson('/api/v1/auth/account/export')
            ->assertOk()
            ->getContent();

        expect($json)->toContain('AliceA');
        expect($json)->not()->toContain('BobB');
    });

    it('renvoie les bons en-têtes Content-Disposition et Cache-Control', function () {
        $user = User::factory()->create();

        Passport::actingAs($user);
        $response = $this->getJson('/api/v1/auth/account/export')
            ->assertOk();

        $disposition = $response->headers->get('Content-Disposition');
        expect($disposition)->toContain('attachment');
        expect($disposition)->toMatch('/office-des-coffres-export-\d{4}-\d{2}-\d{2}\.json/');
        expect($response->headers->get('Cache-Control'))->toContain('no-store');
    });

    it('exporte les rôles correctement (admin et joueur)', function () {
        $admin  = mandateAdmin();
        $player = User::factory()->create();

        Passport::actingAs($admin);
        $adminData = $this->getJson('/api/v1/auth/account/export')
            ->assertOk()
            ->json();
        expect($adminData['account']['roles'])->toContain('admin');

        Passport::actingAs($player);
        $playerData = $this->getJson('/api/v1/auth/account/export')
            ->assertOk()
            ->json();
        expect($playerData['account']['roles'])->toBe([]);
    });

    it('exporte les mandats avec leur statut effectif, sans la note interne', function () {
        $map       = mandateMap();
        $user      = User::factory()->create();
        $character = mandatePlayer($map['cityA'], ['user_id' => $user->id]);

        // Maire actif (in_office_from = started_at = passé → statut 'active')
        approvedMayor($character, $map['cityA'], now()->subDays(7)->format('Y-m-d'));

        // Conseiller élu (in_office_from = null → statut 'elected')
        approvedCouncil($character, $map['provinceA'], now()->subDays(7)->format('Y-m-d'), null, null);

        Passport::actingAs($user);
        $json = $this->getJson('/api/v1/auth/account/export')
            ->assertOk()
            ->getContent();

        $data = json_decode($json, true);
        expect($data['mandates'])->toHaveCount(2);

        $mayor = collect($data['mandates'])->firstWhere('level', 'mayor');
        expect($mayor['status'])->toBe('active');
        expect($mayor['place']['city'])->toBe('Arras');
        expect($mayor['place']['province'])->toBe('Artois');
        expect($mayor['place']['kingdom'])->toBe('Royaume');

        $council = collect($data['mandates'])->firstWhere('level', 'council');
        expect($council['status'])->toBe('elected');
        expect($council['place']['province'])->toBe('Artois');
        expect($council['place']['kingdom'])->toBe('Royaume');

        // La note interne ne doit jamais apparaître
        expect($json)->not()->toContain('"note"');
    });

    it('ne contient ni la valeur du hash du mot de passe, ni celle du remember_token, ni une note saisie', function () {
        $map       = mandateMap();
        $user      = User::factory()->create(['remember_token' => 'jeton-de-memoire-temoin']);
        $character = mandatePlayer($map['cityA'], ['user_id' => $user->id]);
        $mayor     = approvedMayor($character, $map['cityA'], now()->subDays(7)->format('Y-m-d'));
        $mayor->forceFill(['note' => 'note-interne-temoin'])->save();

        Passport::actingAs($user);
        $json = $this->getJson('/api/v1/auth/account/export')->assertOk()->getContent();

        // Témoins : les trois valeurs existent bien en base, l'absence prouve donc quelque chose.
        $user->refresh();
        expect($user->password)->not->toBeEmpty()
            ->and($user->remember_token)->toBe('jeton-de-memoire-temoin')
            ->and($mayor->refresh()->note)->toBe('note-interne-temoin');

        // JSON_UNESCAPED_SLASHES : le hash apparaîtrait tel quel s'il était exporté.
        expect($json)->not->toContain($user->password)
            ->and($json)->not->toContain('jeton-de-memoire-temoin')
            ->and($json)->not->toContain('note-interne-temoin');
    });

    it('déclare son jeu de caractères : application/json; charset=utf-8', function () {
        Passport::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/auth/account/export')->assertOk();

        expect($response->headers->get('Content-Type'))->toBe('application/json; charset=utf-8');
    });

    it('donne le dernier passage, le préavis, la date déclarée et le motif d\'une décision', function () {
        $map       = mandateMap();
        $user      = User::factory()->create();
        $character = mandatePlayer($map['cityA'], ['user_id' => $user->id]);
        $declared  = now()->subDays(7)->format('Y-m-d');
        $mayor     = approvedMayor($character, $map['cityA'], $declared);
        $mayor->forceFill(['decision_reason' => 'motif-temoin'])->save();
        DB::table('users')->where('id', $user->id)->update([
            'last_seen_at'            => '2026-05-01 10:00:00',
            'deletion_notice_sent_at' => '2026-05-02 11:00:00',
        ]);
        DB::table('customs_officers')->insert([
            'character_id'              => $character->id,
            'province_id'               => $map['provinceA']->id,
            'city_id'                   => $map['cityA']->id,
            'status'                    => 'approved',
            'inactivity_notice_sent_at' => '2026-05-03 12:00:00',
            'created_at'                => now(),
            'updated_at'                => now(),
        ]);

        Passport::actingAs($user->fresh());
        $data = $this->getJson('/api/v1/auth/account/export')->assertOk()->json();

        expect($data['version'])->toBe(1)
            ->and($data['account']['deletion_notice_sent_at'])->toBe('2026-05-02T11:00:00Z')
            // `last_seen_at` est réécrit au passage authentifié : seule sa présence est garantie ici.
            ->and($data['account']['last_seen_at'])->toBeString()
            ->and($data['mandates'][0]['declared_started_at'])->toBe($declared)
            ->and($data['mandates'][0]['decision_reason'])->toBe('motif-temoin')
            ->and($data['customs'][0]['inactivity_notice_sent_at'])->toBe('2026-05-03T12:00:00Z');
    });

    it('donne toutes les périodes de poste d\'un mandat de conseil, et le poste demandé', function () {
        atGameTime('2026-05-10 12:00');
        $map       = mandateMap();
        $user      = User::factory()->create();
        $character = mandatePlayer($map['cityA'], ['user_id' => $user->id]);
        $mandate   = approvedCouncil($character, $map['provinceA'], '2026-05-01', '2026-05-02', null);

        $offices = DB::table('council_offices')->orderBy('id')->limit(3)->pluck('key', 'id');
        [$first, $second, $wanted] = $offices->keys()->all();
        foreach ([[$second, '2026-05-06 00:00:00', '2026-07-01 00:00:00'], [$first, '2026-05-02 00:00:00', '2026-05-06 00:00:00']] as [$office, $from, $to]) {
            DB::table('council_office_periods')->insert([
                'council_mandate_id' => $mandate->id, 'council_office_id' => $office, 'started_at' => $from, 'ended_at' => $to,
                'end_reason' => 'fin_du_mandat', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('council_mandates')->where('id', $mandate->id)->update([
            'pending_office_id' => $wanted, 'office_requested_at' => '2026-05-09 09:00:00',
        ]);

        Passport::actingAs($user);
        $council = $this->getJson('/api/v1/auth/account/export')->assertOk()->json('mandates.0');

        expect($council['office_periods'])->toBe([
            ['title' => $offices[$first], 'started_at' => '2026-05-02T00:00:00Z', 'ended_at' => '2026-05-06T00:00:00Z'],
            ['title' => $offices[$second], 'started_at' => '2026-05-06T00:00:00Z', 'ended_at' => '2026-07-01T00:00:00Z'],
        ])
            ->and($council['title'])->toBe($offices[$second])
            ->and($council['office_request'])->toBe(['title' => $offices[$wanted], 'requested_at' => '2026-05-09T09:00:00Z']);
    });

    it('distingue une demande de ne plus avoir de poste de l\'absence de demande', function () {
        atGameTime('2026-05-10 12:00');
        $map       = mandateMap();
        $user      = User::factory()->create();
        $character = mandatePlayer($map['cityA'], ['user_id' => $user->id]);
        $mandate   = approvedCouncil($character, $map['provinceA'], '2026-05-01', '2026-05-02', null);
        Passport::actingAs($user);

        expect($this->getJson('/api/v1/auth/account/export')->json('mandates.0.office_request'))->toBeNull();

        DB::table('council_mandates')->where('id', $mandate->id)->update(['office_requested_at' => '2026-05-09 09:00:00']);

        expect($this->getJson('/api/v1/auth/account/export')->json('mandates.0.office_request'))
            ->toBe(['title' => null, 'requested_at' => '2026-05-09T09:00:00Z']);
    });

    it('renvoie 429 au 7e appel dans la minute', function () {
        $user = User::factory()->create();

        Passport::actingAs($user);

        foreach (range(1, 6) as $_) {
            $this->getJson('/api/v1/auth/account/export')->assertOk();
        }

        $this->getJson('/api/v1/auth/account/export')->assertStatus(429);
    });
});

/**
 * Collecte récursivement tous les noms de clés (string) d'un tableau JSON décodé.
 * Permet de vérifier qu'aucun identifiant interne ni secret n'a fuité.
 */
function collectJsonKeys(array $data): array
{
    $keys = [];
    foreach ($data as $key => $value) {
        if (is_string($key)) {
            $keys[] = $key;
        }
        if (is_array($value)) {
            $keys = array_merge($keys, collectJsonKeys($value));
        }
    }

    return $keys;
}

<?php

use App\Models\AnimCarrouselCompetition;
use App\Models\CharacterInventoryReserve;
use App\Models\CharacterInventorySettings;
use App\Models\CustomsReport;
use App\Models\CustomsWatchlistEntry;
use App\Models\User;
use App\Services\AccountExport;
use App\Services\AccountExportPdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/*
|--------------------------------------------------------------------------
| Parité du PDF (résumé) et du JSON (copie complète) de l'export « mes données »
|--------------------------------------------------------------------------
| Décision de Greg du 11/12/2026 : le PDF donne le compte en entier et, par personnage, sa résidence et des compteurs ;
| le JSON reste la copie complète (second bouton du profil). Le PDF est construit à partir de la structure du JSON
| (AccountExportPdf). Ce test échoue si une section du JSON n'est ni imprimée, ni comptée, ni déclarée hors PDF, si un
| champ du compte ou d'un personnage n'a pas de libellé FR et EN, ou si un compteur imprimé n'est pas le nombre
| d'éléments du JSON pour ce personnage.
*/

/** Un compte complet : maire, conseiller (périodes, demande), douanier retiré, activité de douane, inventaire, rôle. */
function completeExportAccount(): array
{
    atGameTime('2026-05-10 12:00');
    $map = mandateMap();
    $user = User::factory()->create(['email' => 'complet@example.org']);
    $user->forceFill([
        'last_seen_at' => '2026-05-09 08:00:00',
        'deletion_notice_sent_at' => '2026-05-02 11:00:00',
    ])->save();
    $user->assignRole(mandateAdmin()->roles->first());

    $mayorChar = mandatePlayer($map['cityA'], ['user_id' => $user->id, 'pseudo' => 'Aldegonde']);
    $councilChar = mandatePlayer($map['cityA2'], ['user_id' => $user->id, 'pseudo' => 'Berthe']);

    $mayor = approvedMayor($mayorChar, $map['cityA'], '2026-05-01');
    $mayor->forceFill([
        'decision_message' => 'message-maire-temoin',
        'decision_reason' => 'motif-maire-temoin',
        'declared_started_at' => '2026-04-28',
        'note' => 'note-interne-temoin', // trace interne : jamais exportée
    ])->save();

    $council = approvedCouncil($councilChar, $map['provinceA'], '2026-05-01', '2026-05-02');
    $council->forceFill(['decision_message' => 'message-conseil-temoin', 'decision_reason' => 'motif-conseil-temoin'])->save();
    $offices = DB::table('council_offices')->orderBy('id')->limit(3)->pluck('key', 'id');
    [$first, $second, $wanted] = $offices->keys()->all();
    foreach ([[$first, '2026-05-02 00:00:00', '2026-05-06 00:00:00'], [$second, '2026-05-06 00:00:00', '2026-07-01 00:00:00']] as [$office, $from, $to]) {
        DB::table('council_office_periods')->insert([
            'council_mandate_id' => $council->id, 'council_office_id' => $office, 'started_at' => $from, 'ended_at' => $to,
            'end_reason' => 'fin_du_mandat', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    DB::table('council_mandates')->where('id', $council->id)->update(['pending_office_id' => $wanted, 'office_requested_at' => '2026-05-09 09:00:00']);

    DB::table('customs_officers')->insert([
        'character_id' => $councilChar->id, 'province_id' => $map['provinceA']->id, 'city_id' => $map['cityA']->id,
        'status' => 'revoked', 'decision_level' => 2, 'decided_at' => '2026-05-03 10:00:00', 'in_office_from' => '2026-05-03 10:00:00',
        'last_report_at' => '2026-05-08 10:00:00', 'revoked_at' => '2026-05-09 10:00:00', 'revocation_reason' => 'inactivity',
        'inactivity_notice_sent_at' => '2026-05-05 12:00:00', 'created_at' => '2026-05-02 09:00:00', 'updated_at' => now(),
    ]);
    CustomsWatchlistEntry::create([
        'province_id' => $map['provinceA']->id, 'added_by_character_id' => $councilChar->id, 'colour' => 'red', 'added_on' => '2026-05-07',
        'payload' => ['pseudo' => 'Cible_secrete_unique', 'reason' => 'Raison_secrete_unique'],
    ]);
    CustomsReport::create([
        'city_id' => $map['cityA']->id, 'character_id' => $councilChar->id, 'reported_on' => '2026-05-08', 'author_role' => 'customs', 'active' => true,
        'payload' => ['sections' => ['guet' => ['raw' => 'Villageois_secret_unique', 'parser_version' => 1, 'report' => ['villagers' => [], 'declared_total' => 0]]]],
    ]);
    CharacterInventorySettings::create([
        'character_id' => $mayorChar->id, 'version' => 1,
        'data' => [
            'custom' => [['key' => 'cat_a', 'fr' => 'Armes_fr_unique', 'en' => 'Weapons_en_unique']],
            'itemCategories' => ['Epee_unique' => 'cat_a'],
            'visibility' => ['hiddenCategories' => [], 'hiddenItems' => ['Objet_masque_unique']],
        ],
        'inventory' => "Texte_inventaire_ligne1\nTexte_inventaire_ligne2",
        'inventory_saved_at' => '2026-05-04 15:00:00',
    ]);
    CharacterInventoryReserve::create([
        'character_id' => $mayorChar->id,
        'payload' => ['name' => 'Reserve_secrete_unique', 'items' => [['name' => 'Pain_reserve_unique', 'quantity' => 12]]],
    ]);

    AnimCarrouselCompetition::create([
        'slug' => 'tournoi-temoin', 'name' => 'Tournoi_temoin_unique', 'character_id' => $mayorChar->id, 'kingdom_id' => $map['provinceA']->kingdom_id,
        'province_id' => $map['provinceA']->id, 'city_id' => $map['cityA']->id, 'setting' => 'Decor_secret_unique', 'status' => 'open',
    ]);

    $user = $user->fresh();

    return [$user, app(AccountExport::class)->build($user)];
}

function expectedDate(Carbon $date, string $locale): string
{
    return $locale === 'fr' ? $date->format('d/m/Y') : $date->copy()->locale('en')->isoFormat('D MMMM YYYY');
}

/** Les lignes imprimées d'un item de section : « Libellé » => [lignes]. */
function itemLines(array $item): array
{
    $lines = [];
    foreach ($item['rows'] as $row) {
        $lines[$row['label']] = [...($lines[$row['label']] ?? []), ...$row['lines']];
    }

    return $lines;
}

/** Les lignes imprimées du personnage de ce pseudo, dans ce document. */
function characterLines(array $document, string $pseudo): array
{
    foreach ($document['sections'][1]['items'] as $item) {
        if ($item['title'] === $pseudo) {
            return itemLines($item);
        }
    }

    return [];
}

function renderExportPdfHtml(array $data): string
{
    return view('exports.account-export', [
        'logoBase64' => '',
        'documents' => app(AccountExportPdf::class)->documents($data),
    ])->render();
}

test('chaque donnée du JSON d\'un compte complet est imprimée, comptée ou déclarée hors PDF', function () {
    [, $data] = completeExportAccount();

    expect(app(AccountExportPdf::class)->uncovered($data))->toBe([]);
});

test('contrôle positif : une section, un champ du compte ou un champ de personnage ajoutés au JSON sont signalés', function () {
    [, $data] = completeExportAccount();
    $data['module_futur'] = [['nom' => 'x']];
    $data['account']['champ_futur'] = 'v';
    $data['characters'][0]['champ_futur'] = 'v';

    expect(app(AccountExportPdf::class)->uncovered($data))
        ->toEqualCanonicalizing(['module_futur', 'account.champ_futur', 'characters[].champ_futur']);
});

test('une section ajoutée au JSON est signalée même vide dans le compte d\'essai', function () {
    [, $data] = completeExportAccount();
    $data['module_futur'] = [];

    expect(app(AccountExportPdf::class)->uncovered($data))->toBe(['module_futur']);
});

test('un élément d\'une section comptée qui ne nomme pas un personnage du compte est signalé', function () {
    [, $data] = completeExportAccount();
    unset($data['mandates'][0]['character']);
    $data['customs'][0]['character'] = 'Inconnu';

    expect(app(AccountExportPdf::class)->uncovered($data))->toEqualCanonicalizing(['mandates[].character', 'customs[].character']);
});

test('chaque mandat du JSON dit à quel personnage il appartient', function () {
    [, $data] = completeExportAccount();

    expect(collect($data['mandates'])->pluck('character', 'level')->all())->toBe(['mayor' => 'Aldegonde', 'council' => 'Berthe']);
});

test('le compte est imprimé en entier : chaque valeur de la section account, dans chaque langue', function () {
    [, $data] = completeExportAccount();
    $docs = app(AccountExportPdf::class)->documents($data);
    $checked = 0;

    foreach (['fr', 'en'] as $locale) {
        $printed = itemLines($docs[$locale]['sections'][0]['items'][0]);
        foreach ($data['account'] as $key => $value) {
            if ($value === null || $value === []) {
                continue;
            }
            $label = trans('export.fields', [], $locale)['account.'.$key];
            $expected = is_array($value) ? implode(', ', $value)
                : (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value) ? expectedDate(Carbon::parse($value)->setTimezone('Europe/Paris'), $locale) : $value);
            $this->assertSame([$expected], $printed[$label] ?? null, "account.{$key} ({$locale})");
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThanOrEqual(14);   // 7 champs × 2 langues
});

test('les compteurs de chaque personnage sont le nombre d\'éléments du JSON, dans chaque langue', function () {
    [, $data] = completeExportAccount();
    $docs = app(AccountExportPdf::class)->documents($data);
    $perCharacter = fn (string $section, string $pseudo) => count(array_filter($data[$section], fn ($e) => $e['character'] === $pseudo));

    foreach (['fr', 'en'] as $locale) {
        foreach (['Aldegonde', 'Berthe'] as $pseudo) {
            $printed = characterLines($docs[$locale], $pseudo);
            foreach (['mandates', 'customs', 'customs_activity'] as $section) {
                $label = trans('export.counters.'.$section, [], $locale);
                $this->assertSame([(string) $perCharacter($section, $pseudo)], $printed[$label] ?? null, "{$section} / {$pseudo} ({$locale})");
            }
        }
    }

    // Les nombres du compte d'essai, écrits en dur : un compteur qui compterait tout le monde serait vu ici.
    $fr = fn (string $pseudo) => characterLines($docs['fr'], $pseudo);
    expect($fr('Aldegonde')['Postes déclarés et demandes de poste'])->toBe(['1'])
        ->and($fr('Aldegonde')['Demandes de douanier'])->toBe(['0'])
        ->and($fr('Aldegonde')['Activité de douane (entrées et bilans)'])->toBe(['0'])
        ->and($fr('Berthe')['Postes déclarés et demandes de poste'])->toBe(['1'])
        ->and($fr('Berthe')['Demandes de douanier'])->toBe(['1'])
        ->and($fr('Berthe')['Activité de douane (entrées et bilans)'])->toBe(['2']);
});

test('les compétitions du Carrousel sont détaillées, une ligne chacune, pour le personnage qui en a ; la ligne manque pour celui qui n\'en a pas', function () {
    [, $data] = completeExportAccount();
    $docs = app(AccountExportPdf::class)->documents($data);

    expect($data['carrousel_competitions'])->toHaveCount(1)
        ->and($data['carrousel_competitions'][0])->toMatchArray([
            'character' => 'Aldegonde', 'name' => 'Tournoi_temoin_unique', 'slug' => 'tournoi-temoin', 'setting' => 'Decor_secret_unique', 'status' => 'open', 'closed_at' => null,
            'place' => ['city' => 'Arras', 'province' => 'Artois', 'kingdom' => 'Royaume'],
        ])
        ->and(characterLines($docs['fr'], 'Berthe'))->not->toHaveKey('Compétitions du Carrousel')
        ->and(characterLines($docs['en'], 'Berthe'))->not->toHaveKey('Carousel competitions');

    // Une ligne par compétition : nom, adresse, lieu, date d'ouverture (décision de Greg du 21/12/2026).
    $fr = characterLines($docs['fr'], 'Aldegonde')['Compétitions du Carrousel'];
    $en = characterLines($docs['en'], 'Aldegonde')['Carousel competitions'];
    expect($fr)->toHaveCount(1)->and($en)->toHaveCount(1)
        ->and($fr[0])->toStartWith('Tournoi_temoin_unique (adresse : tournoi-temoin) — Arras, Artois, Royaume — ouverte le ')
        ->and($fr[0])->not->toContain('close le')
        ->and($en[0])->toStartWith('Tournoi_temoin_unique (address: tournoi-temoin) — Arras, Artois, Royaume — opened on ');

    // Le décor, texte libre, reste dans la copie complète.
    expect(renderExportPdfHtml($data))->toContain('Tournoi_temoin_unique')->not->toContain('Decor_secret_unique');
});

test('une compétition close du Carrousel porte sa date de clôture dans le PDF, dans chaque langue', function () {
    [, $data] = completeExportAccount();
    $data['carrousel_competitions'][0]['created_at'] = '2026-12-01T10:00:00Z';
    $data['carrousel_competitions'][0]['closed_at'] = '2026-12-20T10:00:00Z';
    $docs = app(AccountExportPdf::class)->documents($data);

    expect(characterLines($docs['fr'], 'Aldegonde')['Compétitions du Carrousel'])
        ->toBe(['Tournoi_temoin_unique (adresse : tournoi-temoin) — Arras, Artois, Royaume — ouverte le 01/12/2026, close le 20/12/2026'])
        ->and(characterLines($docs['en'], 'Aldegonde')['Carousel competitions'])
        ->toBe(['Tournoi_temoin_unique (address: tournoi-temoin) — Arras, Artois, Royaume — opened on 1 December 2026, closed on 20 December 2026']);
});

test('l\'inventaire se lit « enregistré le … » ou « non enregistré », dans chaque langue', function () {
    [, $data] = completeExportAccount();
    $docs = app(AccountExportPdf::class)->documents($data);

    expect(characterLines($docs['fr'], 'Aldegonde')['Inventaire'])->toBe(['enregistré le 04/05/2026'])
        ->and(characterLines($docs['fr'], 'Berthe')['Inventaire'])->toBe(['non enregistré'])
        ->and(characterLines($docs['en'], 'Aldegonde')['Inventory'])->toBe(['saved on 4 May 2026'])
        ->and(characterLines($docs['en'], 'Berthe')['Inventory'])->toBe(['not saved']);
});

test('la résidence de chaque personnage est imprimée, le royaume dans la langue du document', function () {
    [, $data] = completeExportAccount();
    $docs = app(AccountExportPdf::class)->documents($data);

    expect(characterLines($docs['fr'], 'Aldegonde')['Ville de résidence'])->toBe(['Arras'])
        ->and(characterLines($docs['fr'], 'Aldegonde')['Province'])->toBe(['Artois'])
        ->and(characterLines($docs['en'], 'Aldegonde')['City of residence'])->toBe(['Arras']);

    // Le royaume : la valeur du JSON, traduite dans la langue du document quand le fichier de langue la connaît.
    $kingdom = $data['characters'][0]['residence']['kingdom'];
    foreach (['fr', 'en'] as $locale) {
        $expected = trans('export.kingdoms', [], $locale)[$kingdom] ?? $kingdom;
        expect(characterLines($docs[$locale], $data['characters'][0]['pseudo'])[trans('export.fields', [], $locale)['characters[].residence.kingdom']])->toBe([$expected]);
    }
});

test('le détail n\'est plus imprimé : ni postes, ni douane, ni inventaire, ni note, ni secrets', function () {
    [$user, $data] = completeExportAccount();
    $user->forceFill(['remember_token' => 'jeton-de-memoire-temoin'])->save();
    $html = renderExportPdfHtml(app(AccountExport::class)->build($user->fresh()));

    foreach ([
        'message-maire-temoin', 'motif-maire-temoin', 'message-conseil-temoin', 'motif-conseil-temoin', 'forum.example',
        'Cible_secrete_unique', 'Raison_secrete_unique', 'Villageois_secret_unique',
        'Texte_inventaire_ligne1', 'Armes_fr_unique', 'Weapons_en_unique', 'Epee_unique', 'Objet_masque_unique', 'Reserve_secrete_unique', 'Pain_reserve_unique',
        'note-interne-temoin', 'jeton-de-memoire-temoin', $user->password,
        'Commissaire', 'Poste demandé', 'Inactivité', 'Liste rouge',
    ] as $detail) {
        expect($html)->not->toContain($detail);
    }
});

test('la phrase du résumé figure dans chaque langue, une fois, et renvoie au Profil', function () {
    [, $data] = completeExportAccount();
    $html = renderExportPdfHtml($data);

    foreach (['fr', 'en'] as $locale) {
        $note = e(trans('export.summary_note', [], $locale));
        expect(substr_count($html, $note))->toBe(1);
    }
    expect($html)->toContain('se télécharge depuis votre Profil')->and($html)->toContain('can be downloaded from your Profile');
});

test('un pseudo qui ressemble à une date reste tel quel', function () {
    [$user] = completeExportAccount();
    $user->characters()->first()->update(['pseudo' => '2026-05-01']);

    $html = renderExportPdfHtml(app(AccountExport::class)->build($user->fresh()));

    expect($html)->toContain('▸ 2026-05-01');
});

test('l\'anglais écrit « Label: » sans l\'espace français avant les deux-points', function () {
    [, $data] = completeExportAccount();
    $html = renderExportPdfHtml($data);

    expect($html)->toContain('Email:</span>')->and($html)->toContain('Email :</span>');
});

test('le PDF est bilingue : une page en français, puis une en anglais', function () {
    [, $data] = completeExportAccount();
    $html = renderExportPdfHtml($data);

    expect(substr_count($html, 'class="header"'))->toBe(2)
        ->and(strpos($html, 'Résumé de vos données personnelles'))->toBeLessThan(strpos($html, 'Personal data summary'));
});

test('les trois explications de fin figurent dans les deux langues du PDF, et le JSON garde les siennes à l\'identique', function () {
    [, $data] = completeExportAccount();
    $html = renderExportPdfHtml($data);

    foreach (['fr', 'en'] as $locale) {
        foreach (trans('export.not_included', [], $locale) as $text) {
            expect($html)->toContain(e($text));
        }
    }

    // Les textes d'avant la source unique, mot pour mot, sauf « modules accessibles sans compte » (vocabulaire du 12/12/2026, qui remplace
    // « modules publics ») : le JSON n'a pas changé d'un octet par la source unique.
    expect($data['not_included'])->toBe([
        'browser_storage' => 'Vos préférences (thème, langue, consentement) et vos saisies dans les modules accessibles sans compte (Bilan des mines, Guet) sont conservées dans votre navigateur uniquement — elles ne sont pas transmises à nos serveurs et n\'apparaissent donc pas ici. / Your preferences (theme, language, consent) and your entries in the modules available without an account (Mine Balance, Watch) are stored in your browser only — they are not sent to our servers and therefore do not appear here.',
        'shared_data' => 'Les réglages, les réserves et l\'inventaire de la ville ou de la province que vous gérez (maire, commissaire au commerce), ainsi que les naissances et les prix de la nourriture du Livre des naissances et les bilans du Registre financier, sont rattachés au poste et transmis à votre successeur : ils n\'apparaissent pas ici. / The settings, reserves and inventory of the city or province you manage (mayor, Trade Minister), and the births and food prices of the Birth Register and the reports of the Financial Register, are linked to the office and handed on to your successor: they do not appear here.',
        'credentials' => 'Votre mot de passe (stocké sous forme hachée, non réversible) et vos jetons de connexion sont exclus de cet export pour votre sécurité. / Your password (stored as a hash, non-reversible) and your login tokens are excluded from this export for your security.',
    ]);
});

test('la route produit un vrai PDF pour un compte complet', function () {
    [$user] = completeExportAccount();
    Passport::actingAs($user);

    $response = $this->get('/api/v1/auth/account/export/pdf')->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/pdf')
        ->and(substr($response->getContent(), 0, 5))->toBe('%PDF-');
});

test('un inventaire de taille maximale ne ralentit pas le PDF : seul son résumé est imprimé', function () {
    [$user] = completeExportAccount();
    $row = CharacterInventorySettings::firstOrFail();

    // Référence : le même compte avec un petit inventaire. Le PDF pèse déjà ≈ 1,3 Mo à vide (polices embarquées).
    Passport::actingAs($user);
    $baseline = strlen($this->get('/api/v1/auth/account/export/pdf')->assertOk()->getContent());

    // Les plafonds de l'application : 200 000 caractères de texte, 3 000 objets classés et 3 000 objets masqués, 190 caractères par nom.
    $lines = [];
    for ($i = 0; strlen(implode("\n", $lines)) < 200000; $i++) {
        $lines[] = sprintf("Objet de l'inventaire n° %05d\t%d\tÉcus : %d", $i, $i % 97, $i * 3);
    }
    $names = fn (string $prefix) => array_map(fn ($i) => $prefix.sprintf('%04d', $i).str_repeat('x', 150), range(1, 3000));
    $row->update([
        'inventory' => mb_substr(implode("\n", $lines), 0, 200000),
        'data' => [
            'custom' => array_map(fn ($i) => ['key' => 'cat_'.$i, 'fr' => str_repeat('é', 60), 'en' => str_repeat('e', 60)], range(1, 30)),
            'itemCategories' => array_fill_keys($names('Objet_'), 'cat_1'),
            'visibility' => ['hiddenCategories' => ['cat_2'], 'hiddenItems' => $names('Masque_')],
        ],
    ]);
    Passport::actingAs($user->fresh());

    $start = microtime(true);
    $response = $this->get('/api/v1/auth/account/export/pdf')->assertOk();
    $seconds = microtime(true) - $start;

    // Avant le résumé, ce même inventaire demandait 671 secondes et 238 Mo ; la cible de Greg est de 30 secondes au plus.
    expect($seconds)->toBeLessThan(10)
        ->and(substr($response->getContent(), 0, 5))->toBe('%PDF-')
        ->and(strlen($response->getContent()))->toBeLessThan($baseline + 20 * 1024);   // l'inventaire n'ajoute presque rien
});

test('les fichiers de langue de l\'export portent les mêmes clés en français et en anglais', function () {
    expect(array_keys(Arr::dot(trans('export', [], 'fr'))))->toEqualCanonicalizing(array_keys(Arr::dot(trans('export', [], 'en'))));
});

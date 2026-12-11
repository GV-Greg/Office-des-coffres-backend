<?php

use App\Models\CharacterInventorySettings;
use App\Models\CustomsReport;
use App\Models\CustomsWatchlistEntry;
use App\Models\User;
use App\Services\AccountExport;
use App\Services\AccountExportPdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

/*
|--------------------------------------------------------------------------
| Parité du PDF (art. 15) et du JSON (art. 20) de l'export « mes données »
|--------------------------------------------------------------------------
| Le site ne propose que le PDF : il doit dire tout ce que dit le JSON. Le PDF est construit à partir de la
| structure du JSON (AccountExportPdf) ; ce test échoue si une clé du JSON n'a pas de libellé dans les deux
| langues, ou si une valeur du JSON n'arrive pas dans le document rendu. Exclusions déclarées, jamais tacites :
| AccountExportPdf::EXCLUDED (enveloppe du JSON) et ::SUMMARIZED (texte d'inventaire collé, en résumé).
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
        'data' => ['custom' => [['name' => 'a'], ['name' => 'b']], 'itemCategories' => ['x' => 1, 'y' => 2, 'z' => 3]],
        'inventory' => 'Texte_inventaire_secret_unique', 'inventory_saved_at' => '2026-05-04 15:00:00',
    ]);

    $user = $user->fresh();

    return [$user, app(AccountExport::class)->build($user)];
}

/** Toutes les valeurs texte du JSON (clé terminale, valeur), hors listes de valeurs simples. */
function textLeaves(mixed $node, string $key = ''): array
{
    if (is_array($node)) {
        $leaves = [];
        foreach ($node as $k => $child) {
            $leaves = [...$leaves, ...textLeaves($child, is_int($k) ? $key : (string) $k)];
        }

        return $leaves;
    }

    return is_string($node) && $node !== '' ? [[$key, $node]] : [];
}

/**
 * Toutes les feuilles NON texte du JSON (dates, entiers, booléens) : [chemin, clé, valeur]. Les chemins résumés et l'enveloppe en sont écartés.
 *
 * @return list<array{0: string, 1: string, 2: mixed}>
 */
function scalarLeaves(mixed $node, string $path): array
{
    if (isset(AccountExportPdf::SUMMARIZED[$path])) {
        return [];
    }
    if (is_array($node)) {
        $leaves = [];
        if (array_is_list($node) && $node !== [] && is_array($node[0])) {
            $path .= '[]';      // un élément de liste d'objets : `mandates[]`, `mandates[].office_periods[]`
        }
        foreach ($node as $k => $child) {
            $leaves = [...$leaves, ...scalarLeaves($child, is_int($k) ? $path : $path.'.'.$k)];
        }

        return $leaves;
    }

    return $node === null ? [] : [[$path, (string) last_key($path), $node]];
}

function expectedDate(Carbon $date, string $locale): string
{
    return $locale === 'fr' ? $date->format('d/m/Y') : $date->copy()->locale('en')->isoFormat('D MMMM YYYY');
}

function last_key(string $path): string
{
    return Str::afterLast($path, '.');
}

/** Les lignes imprimées d'un document, par libellé : « Validé » => [« oui », « oui »]. */
function printedLines(array $document): array
{
    $lines = [];
    foreach ($document['sections'] as $section) {
        foreach ($section['items'] as $item) {
            foreach ($item['rows'] as $row) {
                $lines[$row['label']] = [...($lines[$row['label']] ?? []), ...$row['lines']];
            }
        }
    }

    return $lines;
}

function renderExportPdfHtml(array $data): string
{
    return view('exports.account-export', [
        'logoBase64' => '',
        'documents' => app(AccountExportPdf::class)->documents($data),
    ])->render();
}

test('toute clé du JSON d\'un compte complet a un libellé en français ET en anglais (ou une exclusion déclarée)', function () {
    [, $data] = completeExportAccount();

    expect(app(AccountExportPdf::class)->unlabelled($data))->toBe([]);
});

test('contrôle positif : une section ajoutée au JSON, ou un champ ajouté à une section, sans libellé, est vu', function () {
    [, $data] = completeExportAccount();
    $data['module_futur'] = [['nom' => 'x']];
    $data['mandates'][0]['champ_futur'] = 'v';

    expect(app(AccountExportPdf::class)->unlabelled($data))->toEqualCanonicalizing(['module_futur[].nom', 'mandates[].champ_futur']);
});

test('une clé du JSON sans libellé s\'imprime quand même, sous son nom brut : rien ne se perd en silence', function () {
    [, $data] = completeExportAccount();
    $data['module_futur'] = [['nom' => 'valeur-future-temoin']];

    $html = renderExportPdfHtml($data);

    expect($html)->toContain('valeur-future-temoin')->and($html)->toContain('nom');
});

test('chaque valeur texte du JSON figure dans le PDF rendu, dans les deux langues', function () {
    [, $data] = completeExportAccount();
    $html = renderExportPdfHtml($data);

    // Ne sont pas imprimées telles quelles : les codes traduits, les dates reformatées, l'enveloppe, le texte d'inventaire en résumé.
    $translated = ['status', 'title', 'kingdom', 'type', 'colour', 'revocation_reason', 'level'];
    $dates = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}Z)?$/';
    // Les réglages et le texte d'inventaire sont en résumé (AccountExportPdf::SUMMARIZED) : leurs valeurs ne sont pas imprimées.
    $subject = Arr::except($data, array_keys(AccountExportPdf::EXCLUDED));
    $subject['inventory'] = array_map(fn (array $row) => Arr::except($row, ['settings', 'last_inventory']), $subject['inventory']);
    $leaves = collect(textLeaves($subject))
        ->reject(fn (array $leaf) => in_array($leaf[0], $translated, true) || preg_match($dates, $leaf[1]));

    expect($leaves->count())->toBeGreaterThan(15);
    foreach ($leaves as [$key, $value]) {
        $this->assertStringContainsString(e($value), $html, "valeur de « {$key} » absente du PDF");
    }
});

test('chaque date, chaque nombre et chaque oui/non du JSON figure sur la ligne de son libellé, dans chaque langue', function () {
    [, $data] = completeExportAccount();
    $docs = app(AccountExportPdf::class)->documents($data);
    $checked = 0;

    foreach (Arr::except($data, array_keys(AccountExportPdf::EXCLUDED)) as $name => $section) {
        foreach (scalarLeaves($section, $name) as [$path, $key, $value]) {
            if (is_string($value) && ! preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}Z)?$/', $value)) {
                continue;   // un texte : vérifié par le test des valeurs texte
            }
            foreach (['fr', 'en'] as $locale) {
                $label = trans('export.fields', [], $locale)[$path] ?? null;
                $printed = printedLines($docs[$locale])[$label] ?? [];
                $expected = match (true) {
                    is_bool($value) => trans($value ? 'export.yes' : 'export.no', [], $locale),
                    is_int($value) => (string) $value,
                    str_ends_with($value, 'Z') => expectedDate(Carbon::parse($value)->setTimezone('Europe/Paris'), $locale),
                    default => expectedDate(Carbon::parse($value), $locale),
                };
                $this->assertNotNull($label, "{$path} sans libellé ({$locale})");
                if (substr_count($path, '[]') > 1) {
                    // Dans une liste imbriquée (périodes de poste) : « Libellé : valeur » sur la ligne de la liste.
                    $parent = trans('export.fields', [], $locale)[Str::beforeLast($path, '[]')];
                    $sep = $locale === 'fr' ? ' : ' : ': ';
                    $this->assertContains($label.$sep.$expected, collect(printedLines($docs[$locale])[$parent] ?? [])->flatMap(fn ($line) => explode(' · ', $line))->all(), "« {$path} » ({$locale}) absent de « {$parent} »");

                    continue;
                }
                $this->assertContains($expected, $printed, "« {$path} » ({$locale}) : « {$expected} » absent de la ligne « {$label} »");
            }
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThan(25);
});

test('une section ajoutée au JSON, même VIDE dans le compte d\'essai, est signalée', function () {
    [, $data] = completeExportAccount();
    $data['module_futur'] = [];

    expect(app(AccountExportPdf::class)->unlabelled($data))->toBe(['module_futur']);
});

test('l\'anglais écrit « Label: » sans l\'espace français avant les deux-points', function () {
    [, $data] = completeExportAccount();
    $html = renderExportPdfHtml($data);

    expect($html)->toContain('Email:</span>')->and($html)->toContain('Email :</span>');
});

test('les valeurs traduites et les dates du JSON s\'impriment dans le format de chaque langue', function () {
    [, $data] = completeExportAccount();
    $docs = app(AccountExportPdf::class)->documents($data);
    $fr = json_encode($docs['fr'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $en = json_encode($docs['en'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    // Statut, poste (ancien et demandé), type d'activité, couleur, raison du retrait : traduits.
    expect($fr)->toContain('Maire de Arras')->and($fr)->toContain('Conseiller comtal — Artois')
        ->and($fr)->toContain('Liste rouge')->and($fr)->toContain('Inactivité')->and($fr)->toContain('Bilan saisi')
        ->and($en)->toContain('Mayor of Arras')->and($en)->toContain('County council — Artois')
        ->and($en)->toContain('Red list')->and($en)->toContain('Inactivity')->and($en)->toContain('Report entered');

    // Dates : jj/mm/aaaa en français, « 6 May 2026 » en anglais ; un jour de jeu reste le même jour.
    expect($fr)->toContain('06/05/2026')->and($fr)->toContain('28/04/2026')->and($fr)->toContain('08/05/2026')
        ->and($en)->toContain('6 May 2026')->and($en)->toContain('28 April 2026')
        // Aucun instant brut (…T…Z) ne doit rester dans le document.
        ->and($fr)->not->toMatch('/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z/')
        ->and($en)->not->toMatch('/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z/');

    // Les périodes de poste et la demande, celles que le PDF n'avait pas : chacune sur sa ligne.
    $council = collect($data['mandates'])->firstWhere('level', 'council');
    foreach ($council['office_periods'] as $period) {
        expect($fr)->toContain(trans('mandates.offices.'.$period['title'], [], 'fr'));
    }
    expect($fr)->toContain('Périodes de poste')->and($en)->toContain('Office periods')
        ->and($fr)->toContain('Poste demandé')->and($en)->toContain('Requested office');
});

test('une demande de ne plus avoir de poste se lit « sans poste », pas comme une absence de demande', function () {
    [$user, $data] = completeExportAccount();
    DB::table('council_mandates')->update(['pending_office_id' => null]);
    $data = app(AccountExport::class)->build($user->fresh());

    $fr = json_encode(app(AccountExportPdf::class)->document($data, 'fr'), JSON_UNESCAPED_UNICODE);

    expect($fr)->toContain('Poste demandé')->and($fr)->toContain('sans poste');
});

test('un pseudo ou un texte qui ressemble à une date reste tel quel', function () {
    [$user] = completeExportAccount();
    $user->characters()->first()->update(['pseudo' => '2026-05-01']);

    $html = renderExportPdfHtml(app(AccountExport::class)->build($user->fresh()));

    expect($html)->toContain('▸ 2026-05-01');
});

test('le texte d\'inventaire collé n\'est jamais imprimé : seul son résumé l\'est', function () {
    [, $data] = completeExportAccount();
    $html = renderExportPdfHtml($data);

    expect($html)->not->toContain('Texte_inventaire_secret_unique')
        ->and($html)->toContain('2 catégorie(s) personnalisée(s), 3 objet(s) classé(s)')
        ->and($html)->toContain('non reproduit dans ce document (30 caractères)');
});

test('jamais la note, le hash du mot de passe, un jeton ni un identifiant interne dans le PDF', function () {
    [$user, $data] = completeExportAccount();
    $user->forceFill(['remember_token' => 'jeton-de-memoire-temoin'])->save();
    $html = renderExportPdfHtml(app(AccountExport::class)->build($user->fresh()));

    expect($html)->not->toContain('note-interne-temoin')
        ->and($html)->not->toContain($user->password)
        ->and($html)->not->toContain('jeton-de-memoire-temoin')
        ->and($html)->not->toContain('renews_id');
});

test('les trois explications de fin figurent dans les deux langues du PDF, et le JSON garde les siennes à l\'identique', function () {
    [, $data] = completeExportAccount();
    $html = renderExportPdfHtml($data);

    foreach (['fr', 'en'] as $locale) {
        foreach (trans('export.not_included', [], $locale) as $text) {
            expect($html)->toContain(e($text));
        }
    }

    // Les textes d'avant la source unique, mot pour mot : le JSON n'a pas changé d'un octet.
    expect($data['not_included'])->toBe([
        'browser_storage' => 'Vos préférences (thème, langue, consentement) et vos saisies dans les modules publics (Bilan des mines, Guet) sont conservées dans votre navigateur uniquement — elles ne sont pas transmises à nos serveurs et n\'apparaissent donc pas ici. / Your preferences (theme, language, consent) and your entries in the public modules (Mine Balance, Watch) are stored in your browser only — they are not sent to our servers and therefore do not appear here.',
        'shared_data' => 'Les réglages et l\'inventaire de la ville ou de la province que vous gérez (maire, commissaire au commerce), ainsi que les naissances et les prix de la nourriture du Livre des naissances, appartiennent à la collectivité, pas à vous : ils n\'apparaissent pas ici. / The settings and inventory of the city or province you manage (mayor, Trade Minister), and the births and food prices of the Birth Register, belong to the community, not to you: they do not appear here.',
        'credentials' => 'Votre mot de passe (stocké sous forme hachée, non réversible) et vos jetons de connexion sont exclus de cet export pour votre sécurité. / Your password (stored as a hash, non-reversible) and your login tokens are excluded from this export for your security.',
    ]);
});

test('le PDF est bilingue : une page en français, puis une en anglais', function () {
    [, $data] = completeExportAccount();
    $html = renderExportPdfHtml($data);

    expect(substr_count($html, 'class="header"'))->toBe(2)
        ->and(strpos($html, 'Export de vos données personnelles'))->toBeLessThan(strpos($html, 'Personal data export'));
});

test('la route produit un vrai PDF pour un compte complet', function () {
    [$user] = completeExportAccount();
    Passport::actingAs($user);

    $response = $this->get('/api/v1/auth/account/export/pdf')->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/pdf')
        ->and(substr($response->getContent(), 0, 5))->toBe('%PDF-');
});

test('les fichiers de langue de l\'export portent les mêmes clés en français et en anglais', function () {
    expect(array_keys(Arr::dot(trans('export', [], 'fr'))))->toEqualCanonicalizing(array_keys(Arr::dot(trans('export', [], 'en'))));
});

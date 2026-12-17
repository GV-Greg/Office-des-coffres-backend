<?php

use App\Services\AccountExport;
use App\Support\PolicyChangelog;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;

/*
| Textes validés du Registre financier (17/12/2026), côté serveur : entrée du journal des versions de la politique, lignes du journal
| d'administration, phrase de l'export du compte, messages d'API. Les textes sont recopiés ici, au mot près, depuis le fichier de
| comportement : jamais lus dans les fichiers du site.
*/

const FIN_SUMMARY_FR = "Un nouvel outil, le Bilan financier, remet en ordre les comptes d'un jour du bureau du bailli ; sans compte, rien n'est enregistré. Avec un compte, le bailli pourra inscrire ces comptes au Registre financier : l'Office conserve sans limite de durée, chiffrés, les comptes du jour, leurs totaux, la trésorerie et, s'il a été collé, le cheptel ; jamais le texte collé ni les « Derniers événements », qui contiennent des noms de joueurs. Ils sont lisibles du bailli, du dirigeant et des anciens titulaires pour leur période ; ils ne figurent pas dans l'export de vos données. Consultez la politique de confidentialité mise à jour pour le détail.";
const FIN_SUMMARY_EN = 'A new tool, the Financial Report, puts back in order a day\'s accounts from the Sheriff\'s office; without an account, nothing is recorded. With an account, the Sheriff will be able to record these accounts in the Financial Register: the Office keeps with no time limit, encrypted, the day\'s accounts, their totals, the treasury and, if it was pasted, the livestock; never the pasted text nor the “Recent events”, which contain player names. They can be read by the Sheriff, the leader and former holders for their period; they are not part of your data export. See the updated privacy policy for details.';

const FIN_EXPORT_FR = "Les réglages, les réserves et l'inventaire de la ville ou de la province que vous gérez (maire, commissaire au commerce), ainsi que les naissances et les prix de la nourriture du Livre des naissances et les bilans du Registre financier, sont rattachés au poste et transmis à votre successeur : ils n'apparaissent pas ici.";
const FIN_EXPORT_EN = 'The settings, reserves and inventory of the city or province you manage (mayor, Trade Minister), and the births and food prices of the Birth Register and the reports of the Financial Register, are linked to the office and handed on to your successor: they do not appear here.';

afterEach(fn () => Carbon::setTestNow());

// ─── Règle 1 : journal des versions de la politique ──────────────────────────

test('l\'entrée 2026-12-17-registre-financier porte le résumé validé, au mot près, et elle est substantielle', function () {
    $entry = (new PolicyChangelog)->find('2026-12-17-registre-financier');

    expect($entry)->not->toBeNull()
        ->and($entry['date'])->toBe('2026-12-17')
        ->and($entry['substantial'])->toBeTrue()
        ->and($entry['decided_by'])->toBe('Greg')
        ->and($entry['summary']['fr'])->toBe(FIN_SUMMARY_FR)
        ->and($entry['summary']['en'])->toBe(FIN_SUMMARY_EN)
        ->and(PolicyChangelog::problems($entry))->toBe([]);
});

test('témoin : l\'entrée précédente du journal reste distincte de la nouvelle', function () {
    $changelog = new PolicyChangelog;
    $old = $changelog->find('2026-12-16-reserves-bilan-des-stocks');
    $new = $changelog->find('2026-12-17-registre-financier');

    expect($old)->not->toBeNull()
        ->and($new['summary']['fr'])->not->toBe($old['summary']['fr'])
        ->and($new['summary']['en'])->not->toBe($old['summary']['en']);
});

// ─── Règle 2 : journal d'administration (français seulement) ─────────────────

test('journal d\'administration : les deux lignes du Bilan financier, au mot près, avec province et pseudo', function () {
    $params = ['province' => 'Artois', 'pseudo' => 'Bailli'];

    expect(trans('dashboard.event_finance_report', $params, 'fr'))->toBe('Bilan financier inscrit : Artois par Bailli')
        ->and(trans('dashboard.event_finance_report_replaced', $params, 'fr'))->toBe('Bilan financier remplacé : Artois par Bailli');
});

test('journal d\'administration : les clés sont déclarées avec les jetons :province et :pseudo, et distinctes', function () {
    $raw = ['province' => ':province', 'pseudo' => ':pseudo'];
    $inscrit = trans('dashboard.event_finance_report', $raw, 'fr');
    $remplace = trans('dashboard.event_finance_report_replaced', $raw, 'fr');

    expect($inscrit)->toBe('Bilan financier inscrit : :province par :pseudo')
        ->and($remplace)->toBe('Bilan financier remplacé : :province par :pseudo')
        ->and($inscrit)->not->toBe($remplace);
});

// ─── Règle 3 : export du compte ──────────────────────────────────────────────

test('l\'export du compte cite les bilans du Registre financier, dans les deux langues', function () {
    expect(trans('export.not_included.shared_data', [], 'fr'))->toBe(FIN_EXPORT_FR)
        ->and(trans('export.not_included.shared_data', [], 'en'))->toBe(FIN_EXPORT_EN);

    $map = mandateMap();
    $user = mandatePlayer($map['cityA'], ['pseudo' => 'Maire'])->user;
    $built = app(AccountExport::class)->build($user->fresh());
    expect($built['not_included']['shared_data'])->toBe(FIN_EXPORT_FR.' / '.FIN_EXPORT_EN);

    Passport::actingAs($user);
    $export = $this->getJson('/api/v1/auth/account/export')->assertOk()->json();
    expect($export['not_included']['shared_data'])->toBe(FIN_EXPORT_FR.' / '.FIN_EXPORT_EN);
});

// ─── Règle 4 : messages d'API ────────────────────────────────────────────────

test('finance.api : mêmes clés en français et en anglais, chacune non vide dans les deux langues', function () {
    $fr = trans('finance.api', [], 'fr');
    $en = trans('finance.api', [], 'en');

    expect($fr)->toBeArray()->not->toBeEmpty()
        ->and($en)->toBeArray()->not->toBeEmpty();

    $keysFr = array_keys($fr);
    $keysEn = array_keys($en);
    sort($keysFr);
    sort($keysEn);
    expect($keysEn)->toBe($keysFr);

    foreach ($keysFr as $key) {
        foreach (['fr' => $fr, 'en' => $en] as $locale => $messages) {
            expect($messages[$key])->toBeString()
                ->and(trim($messages[$key]))->not->toBe('', "finance.api.{$key} vide en {$locale}");
        }
        // Un message traduit ne renvoie pas la clé brute.
        expect(trans("finance.api.{$key}", [], 'fr'))->not->toBe("finance.api.{$key}")
            ->and(trans("finance.api.{$key}", [], 'en'))->not->toBe("finance.api.{$key}");
    }
});

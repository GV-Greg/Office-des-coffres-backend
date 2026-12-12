<?php

use Illuminate\Support\Arr;

/*
|--------------------------------------------------------------------------
| Garde-fou — vocabulaire des textes lus par un joueur (décision de Greg, 12/12/2026)
|--------------------------------------------------------------------------
| Un joueur ne sait pas ce que veut dire « mode privé » ou « mode public ». Les textes du backend (messages d'API, e-mails, panneau
| d'administration, journal de la politique) disent « avec un compte » / « sans compte » (EN : « with an account » / « without an
| account »). Ce test lit `lang/{fr,en}/*.php` et le journal de la politique, VALEURS seulement : les commentaires, les clés et la
| documentation peuvent garder « mode privé » (noms techniques : `mode_private`, `private`, `anonymous`).
|
| Une exception se règle ici, avec sa raison, jamais dans le texte. Mots qui ne disent PAS « avec ou sans compte » et restent permis :
| « page publique » (la page à partager d'une activité), « Procureur public », « historique public des postes », « CDN public ».
*/

function accountVocabularyForbidden(): array
{
    return [
        '/mode\s+(privé|prive|public|anonyme)/iu' => '« mode privé / public / anonyme »',
        '/\b(private|public|anonymous)\s+mode\b/iu' => '« private / public / anonymous mode »',
        '/\ben\s+(privé|public)\b/iu' => '« en privé / en public »',
        '/\bin\s+(private|public)\b/iu' => '« in private / in public »',
        '/\b(deux|both)\s+modes?\b/iu' => '« les deux modes / both modes »',
        '/\b(activités?|grilles?|salles?)\s+(privée|privées|publique|publiques)\b/iu' => '« activité / grille privée ou publique »',
        '/\b(private|public)\s+(activity|activities|grids?)\b/iu' => '« private / public activity or grid »',
        '/\boutils?\s+publics?\b/iu' => '« outils publics »',
        '/\bpublic\s+tools?\b/iu' => '« public tools »',
        '/\boutils?\s+privés?\b/iu' => '« outils privés »',
        '/\bprivate\s+tools?\b/iu' => '« private tools »',
        '/\bmodules?\s+publics?\b/iu' => '« modules publics »',
        '/\bpublic\s+modules?\b/iu' => '« public modules »',
    ];
}

/** Chemin du texte → raison de l'exception. */
function accountVocabularyAllowed(): array
{
    return [];
}

/** @return array<string, string> chemin « fichier.clé » ou « policy.<id> » → texte */
function accountVocabularyTexts(string $lang): array
{
    $texts = [];
    foreach (glob(base_path("lang/{$lang}/*.php")) as $file) {
        foreach (Arr::dot(require $file) as $key => $text) {
            if (is_string($text)) {
                $texts[basename($file, '.php').'.'.$key] = $text;
            }
        }
    }
    foreach (require base_path('resources/policy/changelog.php') as $id => $entry) {
        $texts["policy.{$id}"] = (string) ($entry['summary'][$lang] ?? '');
    }

    return $texts;
}

test('aucun texte du backend ne dit « mode privé », « mode public », « outils publics »… à la place de « avec / sans compte »', function (string $lang) {
    $texts = accountVocabularyTexts($lang);
    expect(count($texts))->toBeGreaterThan(300); // le garde-fou ne tourne pas à vide

    $found = [];
    foreach ($texts as $path => $text) {
        if (isset(accountVocabularyAllowed()[$path])) {
            continue;
        }
        foreach (accountVocabularyForbidden() as $pattern => $label) {
            if (preg_match($pattern, $text)) {
                $found[] = "{$path} : {$label}";
            }
        }
    }

    expect($found)->toBe([]);
})->with(['fr', 'en']);

test('le détecteur reconnaît les formules refusées et laisse passer les autres (contrôle positif)', function () {
    $matches = fn (string $text) => collect(array_keys(accountVocabularyForbidden()))
        ->contains(fn ($pattern) => preg_match($pattern, $text) === 1);

    foreach (['en mode privé', 'in public mode', 'Une activité privée', 'public tools', 'les deux modes', 'outils publics', 'outils privés', 'private tools', 'modules publics', 'public modules'] as $bad) {
        expect($matches($bad))->toBeTrue($bad);
    }
    foreach (["la page publique de l'activité", 'Procureur public', 'avec un compte', 'sans compte', 'Public Prosecutor'] as $fine) {
        expect($matches($fine))->toBeFalse($fine);
    }
});

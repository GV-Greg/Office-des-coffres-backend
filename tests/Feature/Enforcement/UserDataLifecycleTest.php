<?php

use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Garde-fou — cycle de vie des données utilisateur
|--------------------------------------------------------------------------
|
|
| Le 19/09/2026, `password_reset_tokens` a survécu à une suppression de compte en prod : une
| adresse email restait en base après un effacement art. 17. Ce n'était pas une erreur de code,
| mais un oubli — la table n'avait jamais été regardée.
|
| Ce test est **structurel** : il n'exécute aucune suppression, il énumère les tables qui portent
| un lien vers un compte et exige que chacune soit déclarée avec sa catégorie ci-dessous. Une
| future table apparaît → rouge → il faut la classer. C'est ce qui attrape l'oubli ; la régression
| sur ce qui est déjà déclaré est couverte par les tests de suppression de `Feature/Api/AuthTest`.
|
| ⚠️ Limite assumée (stratégie §4) : ce test vérifie qu'une table est *déclarée*, pas que son
| effacement *fonctionne*. L'introspection des clés étrangères diffère entre SQLite (CI) et
| MariaDB (prod), et une table MyISAM ignorerait ses contraintes sans rien signaler. Seule une
| vérification en prod attrape ça.
*/

// Chaque table portant un lien vers un compte, avec sa catégorie. Toute entrée ajoutée ici
// engage une décision : relire le §5 de la stratégie avant d'en poser une nouvelle.
$declaredTables = [
    // A — cascade : la base garantit la suppression, aucun code applicatif nécessaire.
    'characters' => 'A',
    // Mandats (§5quinquies) : un mandat sans titulaire n'a aucune valeur, et la cascade est
    // PORTANTE pour §2-C — une ligne survivante ré-identifierait les entrées de module anonymisées.
    // council_office_periods suit par sa FK council_mandate_id (cascade), sans character_id propre.
    'mayor_mandates' => 'A',
    'council_mandates' => 'A',

    // D — conservation justifiée (fil mandats-historique, Q6 de Greg ; 12). L'historique des postes
    // survit à la suppression d'un compte : l'information est publique en jeu. La table ne porte
    // AUCUNE colonne de lien (pseudo en texte) — déclarée ici quand même, pour que la décision soit
    // écrite. Seule App\Services\AccountDeletion y écrit (AccountDeletionTest).
    'office_history_archive' => 'D',

    // C — pseudonymisation (brief Registre des mines §5) : le relevé est la mémoire de la province,
    // il RESTE ; `character_id` passe à NULL par la base (nullOnDelete), poste et date demeurent.
    // « Pseudonymisé », jamais « anonymisé » : l'historique des postes peut relier date et poste à
    // un nom. Tenu par Mines/MineReportSchemaTest.
    'mine_reports' => 'C',

    // C — prix des mines par période (15/10/2026, Registre lot 2) : donnée COMMUNAUTAIRE de la province,
    // elle sert tous les bilans. `created_by_character_id` / `updated_by_character_id` passent à NULL
    // par la base (nullOnDelete) : le prix reste, son auteur n'est plus nommé. Absente de l'export
    // art. 20 (pas rattachée au compte). Tenu par Mines/MinePriceTest.
    'province_mine_prices' => 'C',

    // A — Décode le code (27/10/2026, REVU le 28/10/2026 : D21, Greg) : une activité PRIVÉE disparaît
    // avec le personnage ou le compte de son organisateur (cascade), avec ses coffres, ses propositions
    // (`character_name` en texte libre, sans lien vers un compte) et sa page publique. Le lot 1 l'avait en C
    // (« une cascade effacerait la participation d'autrui ») : Greg a tranché l'inverse. Une activité SANS
    // COMPTE a `character_id` nul et n'est pas concernée. Tenu par Anim/DecodeWorkflowTest.
    'anim_decode_activities' => 'A',

    // A — Grille des lots (11/11/2026, Greg) : comme Décode le code, une grille PRIVÉE disparaît avec le
    // personnage ou le compte de son organisateur (cascade), avec ses lots (`player` en texte libre, sans lien
    // vers un compte). Une grille SANS COMPTE a `character_id` nul et n'est pas concernée.
    // Tenu par Anim/RewardsGridWorkflowTest.
    'anim_rewards_grids' => 'A',

    // C — compétition du Carrousel (21/12/2026, décision 9 du moteur, Greg) : elle SURVIT à la suppression du personnage ou du compte de son
    // organisateur, close et sans lien. `AccountDeletion` la clôt d'abord, puis `character_id` passe à NULL par la base (nullOnDelete). Le nom
    // de l'organisateur n'est jamais recopié. Sans personnage rattaché, elle est purgée 10 ans après sa clôture (`anim:purge-closed`).
    // Tenu par Anim/CarrouselCompetitionTest.
    'anim_carrousel_competitions' => 'C',

    // A — réglages d'inventaire du PERSONNAGE (11/11/2026, Greg : « c'est l'inventaire du personnage ») et son dernier
    // inventaire collé, chiffré : produit au titre de soi-même (§5ter), il disparaît avec le personnage ou le compte (cascade).
    // Tenu par Inventory/InventorySettingsTest.
    'character_inventory_settings' => 'A',

    // A — réserves du PERSONNAGE (16/12/2026) : des quantités mises de côté dans son propre inventaire, chiffrées ; elles disparaissent avec
    // lui (cascade). Celles d'une ville et d'une province (`city_inventory_reserves`, `province_inventory_reserves`) ne portent AUCUN lien
    // vers un compte : rattachées au poste, sans auteur enregistré. Tenu par Inventory/InventoryReservesTest.
    'character_inventory_reserves' => 'A',

    // C — réglages et dernier inventaire de la VILLE (maire) et réglages de la PROVINCE (commissaire au commerce) : produits au titre
    // d'un poste, rattachés à la ville ou à la province par une vraie FK (§5ter) ; `updated_by_character_id` passe à NULL par la base
    // (nullOnDelete), les réglages restent pour le successeur. Absents de l'export art. 20 (communautaires). Tenu par Inventory/*.
    'city_inventory_settings' => 'C',
    'province_inventory_settings' => 'C',

    // C — HISTORIQUE des inventaires de la province (Cowork et Greg, 11/11/2026, fil inventaire-bilans), calqué sur mine_reports :
    // la mémoire de la province, transmise d'un commissaire au commerce au suivant. `character_id` passe à NULL par la base
    // (nullOnDelete), l'exemplaire reste. Texte chiffré. Tenu par Inventory/ProvinceInventoryTest.
    'province_inventory_snapshots' => 'C',

    // C — HISTORIQUE des inventaires de la VILLE (Cowork et Greg, 20/11/2026, fil registre-stocks, Q1-A : une table par niveau), jumeau de
    // province_inventory_snapshots : la mémoire de la ville, transmise d'un maire au suivant. `character_id` passe à NULL par la base
    // (nullOnDelete), l'exemplaire reste. Texte chiffré. Tenu par Inventory/CityInventoryRegistryTest.
    'city_inventory_snapshots' => 'C',

    // A — douaniers (module Sécurité, 21/11/2026, Greg : demande opt-in validée par le trio). Un rôle sans titulaire n'a aucune valeur :
    // `character_id` en cascadeOnDelete. `decided_by_character_id` / `revoked_by_character_id` passent à NULL par la base (nullOnDelete) :
    // la décision reste, son auteur n'est plus nommé. Section « customs » de l'export art. 20. Tenu par Security/CustomsOfficersTest.
    'customs_officers' => 'A',

    // C — réglages de sécurité de la PROVINCE (durée d'inactivité du douanier), écrits par le prévôt, le connétable ou le niveau 2 :
    // `updated_by_character_id` passe à NULL par la base (nullOnDelete), le réglage reste pour le successeur. Absents de l'export
    // art. 20 (communautaires). Tenu par Security/CustomsOfficersTest.
    'province_security_settings' => 'C',

    // C — bilans de défense (module Sécurité, PR 3-1, 22/11/2026) : mémoire de la VILLE, transmise d'un titulaire au suivant. `character_id` passe
    // à NULL par la base (nullOnDelete), le bilan reste ; payload chiffré (brut collé + analyse). Conservation sans limite (politique §5),
    // « le lien est supprimé », jamais « anonymisé ». Hors export (trace d'activité sans contenu). Tenu par Security/CustomsReportsTest.
    'customs_reports' => 'C',

    // C — listes rouge et verte d'une PROVINCE : `added_by_character_id` passe à NULL par la base (nullOnDelete), l'entrée reste ; pseudo et
    // raison chiffrés ; un retrait SUPPRIME la ligne (choix B de Greg). Hors export (trace d'activité sans contenu). Tenu par
    // Security/CustomsWatchlistTest.
    'customs_watchlist_entries' => 'C',

    // C — Livre des naissances (27/11/2026, politique §5) : la mémoire de la province, transmise d'un titulaire au suivant.
    // Les liens vers le personnage auteur (`character_id`, `withdrawn_by_character_id`, `created_by_…`, `updated_by_…`) passent à
    // NULL par la base (nullOnDelete) : la ligne reste. Naissances chiffrées. Absentes de l'export art. 20. Tenu par Livestock/*.
    'livestock_births' => 'C',
    'province_feed_prices' => 'C',

    // C — Registre financier (17/12/2026, politique §5) : la mémoire de gestion de la province, transmise d'un titulaire au suivant.
    // `character_id` passe à NULL par la base (nullOnDelete), le bilan reste ; comptes chiffrés, jamais le texte collé. Conservation
    // sans limite ; « le lien est supprimé ». Absent de l'export art. 20. Tenu par Finance/FinanceReportTest.
    'finance_reports' => 'C',

    // A — trace d'envoi de `policy:notify` PAR DESTINATAIRE (12/12/2026, corrections du contrôleur lot 4, `04` § 5) : « qui a reçu quel
    // e-mail de politique ». Elle disparaît avec le compte (`user_id` cascadeOnDelete), et 30 jours après la clôture de l'entrée (`policy:prune-recipients`). Tenu par Policy/PolicyNotifyTest.
    'policy_notification_recipients' => 'A',

    // B — nettoyage explicite dans App\Services\AccountDeletion (tous les chemins de suppression,
    // depuis le 04/10/2026) ou par un hook de paquet.
    // Ces tables ne peuvent pas porter de FK vers `users` : colonne indexée sans contrainte
    // (OAuth), clé par email, ou pivot polymorphe.
    'oauth_access_tokens' => 'B',
    'oauth_refresh_tokens' => 'B',
    'oauth_auth_codes' => 'B',
    'oauth_device_codes' => 'B',
    'password_reset_tokens' => 'B',
    'model_has_roles' => 'B',
    'model_has_permissions' => 'B',
];

// La détection est `accountLinkedTables()` (tests/Pest.php), partagée avec AccountExportCoverageTest :
// noms de colonnes avec ou sans préfixe, pivot `model_id`, clés étrangères vers `users` ou `characters`.

$categories = <<<'TXT'
    A — cascade (FK ->cascadeOnDelete, le défaut)
    B — nettoyage explicite dans AccountDeletion (ou par un hook de paquet, à vérifier)
    C — anonymisation (user_id à NULL, contenu conservé) — pour la donnée dont d'autres dépendent
    D — conservation justifiée, à condition d'être non réidentifiante
    TXT;

$howToFix = <<<TXT

    → Règle : la stratégie des données utilisateur (backend/docs/ARCHITECTURE.md, « Schéma de la base »)
    → Les quatre catégories possibles :
    {$categories}

    Les trois questions du §5, dans l'ordre :
      1. Cette donnée intéresse-t-elle quelqu'un d'autre que son auteur ? Non → A, terminé.
      2. Peut-elle survivre sans son auteur ? Oui → C (et la table doit être conçue pour).
      3. La table peut-elle porter une FK vers `users` ? Non → B, ligne explicite dans
         AccountDeletion ET entrée dans ce test.

    Ajouter la ligne ici sans répondre à ces trois questions ne fait que désactiver le garde-fou.
    TXT;

test('toute table portant un lien vers un compte est déclarée avec sa catégorie',
    function () use ($declaredTables, $howToFix) {
        $undeclared = array_values(array_diff(accountLinkedTables(), array_keys($declaredTables)));

        expect($undeclared)->toBe([], sprintf(
            "Table(s) rattachée(s) à un compte sans catégorie déclarée : %s.\n".
            'Elles seront effacées, anonymisées ou conservées — mais il faut le décider,%s',
            implode(', ', $undeclared),
            $howToFix
        ));
    });

test('une table rattachée à un personnage par un nom préfixé, sans catégorie, est vue', function () use ($declaredTables) {
    Schema::create('essai_validation', fn ($t) => $t->unsignedBigInteger('validated_by_character_id'));

    expect(array_diff(accountLinkedTables(), array_keys($declaredTables)))->toContain('essai_validation');
});

test('la liste déclarée ne contient pas de table disparue du schéma', function () use ($declaredTables) {
    // Le pendant du test ci-dessus : une table supprimée par une migration doit sortir de la
    // liste, sinon elle finit par couvrir un nom qui ne veut plus rien dire.
    $missing = array_values(array_filter(
        array_keys($declaredTables),
        fn (string $table) => ! Schema::hasTable($table)
    ));

    expect($missing)->toBe([], sprintf(
        'Table(s) déclarée(s) mais absente(s) du schéma : %s. Retirer ces entrées de la liste.',
        implode(', ', $missing)
    ));
});

test('chaque table déclarée porte une catégorie connue', function () use ($declaredTables, $categories) {
    $invalid = array_keys(array_filter(
        $declaredTables,
        fn (string $category) => ! in_array($category, ['A', 'B', 'C', 'D'], true)
    ));

    expect($invalid)->toBe([], sprintf(
        "Catégorie inconnue pour : %s.\nLes seules valeurs possibles sont :\n%s",
        implode(', ', $invalid),
        $categories
    ));
});

<?php

use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Garde-fou — couverture de l'export art. 20 RGPD
|--------------------------------------------------------------------------
|
| Jumeau de UserDataLifecycleTest.php pour l'export : chaque table déclarée
| dans ce dernier doit aussi figurer ici, marquée EXPORTÉE ou EXCLUE.
|
| Nouvelle table dans UserDataLifecycleTest → la déclarer ici aussi.
| Une table absente de cette liste fait passer le test au rouge.
|
| Implémentation : App\Services\AccountExport.
*/

$exportDecisions = [
    // Exportée : section "characters" — données fournies par le joueur.
    'characters' => 'exported',

    // Exportées : section "mandates" — données fournies par le joueur, plus les décisions
    // le concernant. La note interne (texte admin) est exclue, jamais exportée.
    'mayor_mandates'   => 'exported',
    'council_mandates' => 'exported',

    // D — conservation justifiée (historique public). Aucune colonne de lien vers un compte
    // encore actif (pseudo en texte) : non exportée, le compte rattaché n'existe plus.
    'office_history_archive' => 'excluded',

    // A — grille des lots (character_id cascadeOnDelete, catégorie A depuis le 11/11/2026, comme Décode le code : une grille
    // PRIVÉE disparaît avec le personnage ou le compte). Non exportée pour l'instant : les lots portent des noms de joueurs
    // qui ne sont pas ceux de l'organisateur ; une section dédiée viendra avec le lot export animation.
    'anim_rewards_grids' => 'excluded',

    // A — activité Décode le code (privé : character_id catégorie A). Non exportée pour l'instant :
    // les codes de coffre sont chiffrés (MODULE_DATA_KEY) et ne doivent pas partir en export brut ;
    // les propositions sont des données de participants, non uniquement du créateur. Une section
    // dédiée sera ajoutée à AccountExport lors du lot export animation.
    'anim_decode_activities' => 'excluded',

    // C — compétitions du Carrousel : ce que l'organisateur a saisi (nom, lieu, décor, dates, état). Section « carrousel_competitions »
    // de AccountExport.
    'anim_carrousel_competitions' => 'exported',

    // C — relevé communautaire de la province. character_id -> NULL à la suppression.
    // Non exporté : données communautaires, pas propriété exclusive de l'auteur.
    'mine_reports' => 'excluded',

    // A — réglages d'inventaire du personnage et dernier inventaire collé : des données que le joueur a fournies (art. 20).
    // Section « inventory » de AccountExport, texte collé déchiffré compris.
    'character_inventory_settings' => 'exported',

    // A — réserves du personnage : section « inventory_reserves » de AccountExport.
    'character_inventory_reserves' => 'exported',

    // C — réglages et inventaire de la ville, réglages de la province et HISTORIQUE de ses inventaires : communautaires,
    // pas propriété de l'auteur. Non exportés (mêmes raisons que mine_reports) ; AccountExport le dit dans `not_included.shared_data`.
    'city_inventory_settings' => 'excluded',
    'province_inventory_settings' => 'excluded',
    'province_inventory_snapshots' => 'excluded',
    // C — HISTORIQUE des inventaires de la ville (registre des stocks, 20/11/2026) : même raison que celui de la province.
    'city_inventory_snapshots' => 'excluded',

    // A — douaniers (module Sécurité, 21/11/2026) : le statut du joueur (demande, accès, dates) est une donnée du compte. Section « customs »
    // de AccountExport. C — réglages de sécurité de la province : communautaires, non exportés.
    'customs_officers' => 'exported',
    'province_security_settings' => 'excluded',

    // C — bilans de défense et listes rouge/verte (module Sécurité, 22/11/2026) : NON exportés, décision de Greg (« beaucoup trop de
    // données » pour les bilans ; pas de contenu de liste non plus). L'export ne porte qu'une TRACE D'ACTIVITÉ sans contenu (section
    // `customs.activity` de AccountExport : date, ville ou couleur, sections), jamais un pseudo, une raison ni un texte de bilan.
    'customs_reports' => 'excluded',
    'customs_watchlist_entries' => 'excluded',

    // C — prix communautaires de la province.
    // Non exportés : mêmes raisons que mine_reports.
    'province_mine_prices' => 'excluded',

    // C — Livre des naissances : données communautaires de la province (naissances, prix de la nourriture). Non exportées ;
    // AccountExport le dit dans `not_included.shared_data`.
    'livestock_births' => 'excluded',
    'province_feed_prices' => 'excluded',

    // C — Registre financier : comptes de la province, transmis au successeur. Non exportés ; AccountExport le dit dans
    // `not_included.shared_data`.
    'finance_reports' => 'excluded',

    // A — trace d'envoi des e-mails de politique (`policy:notify`, lot 4 des corrections du contrôleur) : entrée du journal, compte,
    // date d'envoi. Trace d'exploitation sans contenu, qui disparaît avec le compte : non exportée (l'e-mail lui-même est une
    // information légale que le compte a reçue à son adresse).
    'policy_notification_recipients' => 'excluded',

    // Secrets techniques — exclus volontairement pour la sécurité du joueur
    // (brief §1 et section "not_included.credentials" de l'export).
    'oauth_access_tokens'  => 'excluded',
    'oauth_refresh_tokens' => 'excluded',
    'oauth_auth_codes'     => 'excluded',
    'oauth_device_codes'   => 'excluded',
    'password_reset_tokens' => 'excluded',

    // Exportée : noms des rôles dans "account.roles" (droit d'accès art. 15).
    'model_has_roles' => 'exported',

    // Exclue : aucune permission directe attribuée sur ce projet.
    // À exporter comme les rôles si ce modèle change.
    'model_has_permissions' => 'excluded',
];

// La détection est `accountLinkedTables()` (tests/Pest.php), partagée avec UserDataLifecycleTest.

test('toute table liée à un compte a une décision d\'export déclarée',
    function () use ($exportDecisions) {
        $undeclared = array_values(array_diff(accountLinkedTables(), array_keys($exportDecisions)));

        expect($undeclared)->toBe([], sprintf(
            "Table(s) liée(s) à un compte sans décision d'export : %s.\n" .
            "Déclarer 'exported' ou 'excluded' (avec la raison) dans AccountExportCoverageTest.",
            implode(', ', $undeclared)
        ));
    });

// Preuve sur des tables d'essai : sans décision, elles feraient échouer le test ci-dessus.
test('une table rattachée par n\'importe quel nom de colonne est vue et reste sans décision',
    function (string $table, Closure $columns) use ($exportDecisions) {
        Schema::create($table, $columns);

        expect(array_diff(accountLinkedTables(), array_keys($exportDecisions)))->toContain($table);
    })->with([
        'préfixe devant character_id' => ['essai_relecture', fn ($t) => $t->unsignedBigInteger('reviewed_by_character_id')],
        'préfixe devant user_id' => ['essai_saisie', fn ($t) => $t->unsignedBigInteger('created_by_user_id')],
        'préfixe devant email' => ['essai_contact', fn ($t) => $t->string('contact_email')],
        'clé étrangère au nom libre vers characters' => ['essai_parrain', fn ($t) => $t->foreignId('parrain')->constrained('characters')],
        'clé étrangère au nom libre vers users' => ['essai_auteur', fn ($t) => $t->foreignId('auteur')->constrained('users')],
    ]);

test('une table sans lien avec un compte n\'est pas signalée', function () {
    Schema::create('essai_sans_lien', fn ($t) => $t->string('libelle'));

    expect(accountLinkedTables())->not->toContain('essai_sans_lien');
});

test('la liste des décisions ne contient pas de table disparue du schéma',
    function () use ($exportDecisions) {
        $missing = array_values(array_filter(
            array_keys($exportDecisions),
            fn (string $table) => ! Schema::hasTable($table)
        ));

        expect($missing)->toBe([], sprintf(
            'Table(s) déclarée(s) dans AccountExportCoverageTest mais absente(s) du schéma : %s. ' .
            'Retirer ces entrées de la liste.',
            implode(', ', $missing)
        ));
    });

test('chaque décision est "exported" ou "excluded"',
    function () use ($exportDecisions) {
        $invalid = array_keys(array_filter(
            $exportDecisions,
            fn (string $decision) => ! in_array($decision, ['exported', 'excluded'], true)
        ));

        expect($invalid)->toBe([], sprintf(
            'Valeur inconnue pour : %s. Seules "exported" et "excluded" sont valides.',
            implode(', ', $invalid)
        ));
    });

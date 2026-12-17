<?php

use App\Console\Commands\CheckModuleData;
use App\Support\FinanceReportDocument;
use App\Support\InventoryReserveDocument;
use App\Support\ModuleDataEncrypter;

/*
|--------------------------------------------------------------------------
| Garde-fou — une colonne chiffrée tient ce que la validation laisse entrer
|--------------------------------------------------------------------------
|
| Corrections du contrôleur, lot 4 (Q13). Une valeur chiffrée pèse ≈ 1,78 × son clair + 175 octets ; un `TEXT`
| de MariaDB tient 65 535 octets, soit ≈ 36 000 octets de clair. Un collage de 200 000 caractères donnait donc une
| erreur 500 en production. SQLite (les tests) ne borne pas un `TEXT` : ce test calcule la taille chiffrée de ce que
| chaque colonne peut recevoir, et exige que toute colonne qui dépasse soit élargie par la migration du lot.
|
| Une nouvelle colonne chiffrée (CheckModuleData::ENCRYPTED_COLUMNS) doit déclarer ici ce que sa validation laisse entrer.
*/

const TEXT_CAPACITY = 65535;
const MEDIUMTEXT_CAPACITY = 16777215;

/** table.colonne => octets de clair au pire (UTF-8 à 4 octets par caractère), d'après la validation de la route qui l'écrit. */
function maximumPlainBytes(): array
{
    $paste = 200000 * 4;   // InventoryText::MAX_LENGTH, `raw` de MineReportController
    // Une réserve : son nom, et 300 objets (nom, quantité, enveloppe JSON).
    $reserve = InventoryReserveDocument::MAX_NAME * 4 + 50 + InventoryReserveDocument::MAX_ITEMS * (InventoryReserveDocument::MAX_ITEM_NAME * 4 + 50);

    return [
        'mine_reports.payload' => $paste + 20000,                       // collage + relevé analysé + prix
        'customs_reports.payload' => 3 * 100000 * 4 + 20000,            // `raw` jusqu'à 100 000 caractères par section
        'character_inventory_settings.inventory' => $paste,
        'city_inventory_settings.inventory' => $paste,
        'province_inventory_snapshots.payload' => $paste,
        'city_inventory_snapshots.payload' => $paste,
        'character_inventory_reserves.payload' => $reserve,
        'city_inventory_reserves.payload' => $reserve,
        'province_inventory_reserves.payload' => $reserve,
        'province_inventory_snapshots.reserves' => InventoryReserveDocument::MAX_ACTIVE * $reserve,
        'city_inventory_snapshots.reserves' => InventoryReserveDocument::MAX_ACTIVE * $reserve,
        'customs_watchlist_entries.payload' => (40 + 300) * 4 + 100,    // pseudo (40) + raison (300)
        'livestock_births.payload' => 2000,
        'finance_reports.payload' => FinanceReportDocument::maxPlainBytes(),   // comptes bornés, jamais le texte collé : reste un TEXT
        'anim_decode_secrets.code' => 100,
        'anim_decode_activities.organizer_email' => 255 * 4,
        'anim_rewards_grids.organizer_email' => 255 * 4,
    ];
}

/** @return array<int, string> table.colonne élargies par la migration du lot 4 (lues dans son fichier : SQLite ne distingue pas TEXT de MEDIUMTEXT). */
function widenedByMigration(): array
{
    $source = file_get_contents(database_path('migrations/2026_12_12_000001_widen_encrypted_text_columns_to_mediumtext.php'));
    preg_match("/private const COLUMNS = \[(.*?)\n    \];/s", $source, $block);
    preg_match_all("/'(\w+)' => \['(\w+)' => (?:true|false)\]/", $block[1] ?? '', $found, PREG_SET_ORDER);

    return [...array_map(fn (array $m) => $m[1].'.'.$m[2], $found), ...bornWide()];
}

/** @return list<string> table.colonne créées d'emblée en MEDIUMTEXT par la migration des réserves (lues dans son fichier, pour la même raison). */
function bornWide(): array
{
    $source = file_get_contents(database_path('migrations/2026_12_16_000001_create_inventory_reserves_tables.php'));
    expect($source)->toContain("mediumText('payload')")->and($source)->toContain("mediumText('reserves')");

    return [
        'character_inventory_reserves.payload', 'city_inventory_reserves.payload', 'province_inventory_reserves.payload',
        'province_inventory_snapshots.reserves', 'city_inventory_snapshots.reserves',
    ];
}

function encryptedLength(int $plainBytes): int
{
    return strlen(app(ModuleDataEncrypter::class)->encrypt(str_repeat('a', $plainBytes), false));
}

test('chaque colonne chiffrée déclare ce que sa validation laisse entrer', function () {
    $declared = array_keys(maximumPlainBytes());
    $real = collect(CheckModuleData::ENCRYPTED_COLUMNS)->flatMap(fn ($columns, $table) => array_map(fn ($column) => $table.'.'.$column, $columns))->values()->all();

    expect(array_values(array_diff($real, $declared)))->toBe([], 'Colonne chiffrée sans taille maximale déclarée dans ce test.')
        ->and(array_values(array_diff($declared, $real)))->toBe([], 'Colonne déclarée ici qui n\'est plus chiffrée.');
});

test('toute colonne chiffrée dont la valeur peut dépasser un TEXT est élargie par la migration', function () {
    $widened = widenedByMigration();
    expect($widened)->not->toBe([]);

    $tooSmall = [];
    foreach (maximumPlainBytes() as $column => $bytes) {
        if (encryptedLength($bytes) > TEXT_CAPACITY && ! in_array($column, $widened, true)) {
            $tooSmall[] = $column;
        }
    }

    expect($tooSmall)->toBe([], 'Ces colonnes chiffrées peuvent recevoir plus de 65 535 octets : élargir en MEDIUMTEXT.');
});

test('une colonne élargie tient la valeur chiffrée la plus grosse que la validation permet', function () {
    foreach (widenedByMigration() as $column) {
        expect(encryptedLength(maximumPlainBytes()[$column]))->toBeLessThanOrEqual(MEDIUMTEXT_CAPACITY, $column);
    }
});

test('la règle du lot : environ 36 000 octets de clair remplissent un TEXT une fois chiffrés', function () {
    expect(encryptedLength(36000))->toBeLessThanOrEqual(TEXT_CAPACITY)
        ->and(encryptedLength(37000))->toBeGreaterThan(TEXT_CAPACITY);
});

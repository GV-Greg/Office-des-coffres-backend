<?php

use App\Models\ItemIcon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Migration `icon_ref` : conversion en place et retour en arrière
|--------------------------------------------------------------------------
| La migration est rejouée sur la base des tests (SQLite) : `down()` remet l'ancienne table, on y range des lignes
| comme en production, puis `up()` les convertit. ⚠️ Seul le job CI `migrations` l'éprouve sur MariaDB.
*/

function iconRefMigration(): object
{
    return require database_path('migrations/2026_12_13_000001_replace_game_item_id_with_icon_ref_on_item_icons_table.php');
}

/** Remet la table d'avant (vide), avec des lignes de production. */
function oldItemIconsTable(array $rows): void
{
    iconRefMigration()->down();
    foreach ($rows as $row) {
        DB::table('item_icons')->insert([...$row, 'created_at' => now(), 'updated_at' => now()]);
    }
}

test('conversion en place : chaque ligne garde ses noms et reçoit son numéro en texte', function () {
    oldItemIconsTable([
        ['item_name' => 'Miche de pain', 'item_name_plural' => 'Miches de pain', 'game_item_id' => 50],
        ['item_name' => 'Fer', 'item_name_plural' => null, 'game_item_id' => 1089],
    ]);
    expect(Schema::hasColumn('item_icons', 'game_item_id'))->toBeTrue()
        ->and(Schema::hasColumn('item_icons', 'icon_ref'))->toBeFalse();

    iconRefMigration()->up();

    expect(Schema::hasColumn('item_icons', 'game_item_id'))->toBeFalse();
    $rows = DB::table('item_icons')->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->item_name)->toBe('Miche de pain')
        ->and($rows[0]->item_name_plural)->toBe('Miches de pain')
        ->and($rows[0]->icon_ref)->toBe('50')
        ->and($rows[1]->icon_ref)->toBe('1089')
        ->and($rows[1]->name_en)->toBeNull()
        ->and($rows[1]->name_en_plural)->toBeNull();

    // Après la conversion, deux lignes peuvent partager une référence, et une référence est obligatoire.
    ItemIcon::create(['item_name' => 'Autre', 'icon_ref' => '50']);
    expect(fn () => DB::table('item_icons')->insert(['item_name' => 'Sans icône']))->toThrow(Exception::class);
});

test('conversion : un numéro nul arrête la migration avant tout changement', function () {
    oldItemIconsTable([['item_name' => 'Fer', 'item_name_plural' => null, 'game_item_id' => 0]]);

    expect(fn () => iconRefMigration()->up())->toThrow(RuntimeException::class);

    expect(Schema::hasColumn('item_icons', 'game_item_id'))->toBeTrue()
        ->and(Schema::hasColumn('item_icons', 'icon_ref'))->toBeFalse()
        ->and(DB::table('item_icons')->value('game_item_id'))->toEqual(0);
});

test('conversion : une ligne restée sans référence arrête la migration, la référence ne devient pas obligatoire', function () {
    // L'état que le second contrôle doit attraper : l'ancienne colonne n'est plus là, et une ligne n'a pas de référence.
    oldItemIconsTable([['item_name' => 'Fer', 'item_name_plural' => null, 'game_item_id' => 3]]);
    Schema::table('item_icons', fn ($t) => $t->string('icon_ref', 40)->nullable());
    Schema::table('item_icons', fn ($t) => $t->dropUnique(['game_item_id']));
    Schema::table('item_icons', fn ($t) => $t->dropColumn('game_item_id'));

    expect(fn () => iconRefMigration()->up())->toThrow(RuntimeException::class);

    expect(DB::table('item_icons')->value('icon_ref'))->toBeNull()
        ->and(Schema::hasIndex('item_icons', ['icon_ref']))->toBeFalse();

    // Témoin : la référence une fois donnée, la relance aboutit.
    DB::table('item_icons')->update(['icon_ref' => '3']);
    iconRefMigration()->up();
    expect(Schema::hasIndex('item_icons', ['icon_ref']))->toBeTrue();
});

test('migration interrompue : relancée, elle reprend où elle s\'était arrêtée', function (Closure $interrupt) {
    // MariaDB n'annule pas un ALTER : on met la table dans l'état laissé par un arrêt, puis on relance.
    oldItemIconsTable([['item_name' => 'Miche de pain', 'item_name_plural' => 'Miches de pain', 'game_item_id' => 50]]);
    $interrupt();

    iconRefMigration()->up();

    expect(Schema::hasColumn('item_icons', 'game_item_id'))->toBeFalse()
        ->and(Schema::hasIndex('item_icons', ['icon_ref']))->toBeTrue()
        ->and(Schema::hasIndex('item_icons', ['name_en'], 'unique'))->toBeTrue()
        ->and(Schema::hasIndex('item_icons', ['name_en_plural'], 'unique'))->toBeTrue()
        ->and(DB::table('item_icons')->value('icon_ref'))->toBe('50')
        ->and(fn () => DB::table('item_icons')->insert(['item_name' => 'Sans icône']))->toThrow(Exception::class);
})->with([
    'après l\'ajout de icon_ref seul' => [fn () => Schema::table('item_icons', fn ($t) => $t->string('icon_ref', 40)->nullable())],
    'après le retrait de l\'index unique' => [function () {
        Schema::table('item_icons', fn ($t) => $t->string('icon_ref', 40)->nullable());
        DB::table('item_icons')->update(['icon_ref' => '50']);
        Schema::table('item_icons', fn ($t) => $t->dropUnique(['game_item_id']));
    }],
    'après le retrait de game_item_id' => [function () {
        Schema::table('item_icons', fn ($t) => $t->string('icon_ref', 40)->nullable());
        Schema::table('item_icons', fn ($t) => $t->string('name_en', 150)->nullable()->unique());
        DB::table('item_icons')->update(['icon_ref' => '50']);
        Schema::table('item_icons', fn ($t) => $t->dropUnique(['game_item_id']));
        Schema::table('item_icons', fn ($t) => $t->dropColumn('game_item_id'));
    }],
]);

test('retour en arrière : permis quand chaque référence est un numéro seul et non partagé', function () {
    ItemIcon::create(['item_name' => 'Miche de pain', 'item_name_plural' => 'Miches de pain', 'icon_ref' => '50']);

    iconRefMigration()->down();

    $row = DB::table('item_icons')->first();
    expect(Schema::hasColumn('item_icons', 'icon_ref'))->toBeFalse()
        ->and($row->game_item_id)->toEqual(50)
        ->and($row->item_name_plural)->toBe('Miches de pain');

    iconRefMigration()->up();
});

test('retour en arrière refusé, sans rien toucher, pour une variante, un code ou une référence partagée', function (array $refs) {
    foreach ($refs as $i => $ref) {
        ItemIcon::create(['item_name' => "Item {$i}", 'icon_ref' => $ref]);
    }

    expect(fn () => iconRefMigration()->down())->toThrow(RuntimeException::class);

    expect(Schema::hasColumn('item_icons', 'icon_ref'))->toBeTrue()
        ->and(Schema::hasColumn('item_icons', 'game_item_id'))->toBeFalse()
        ->and(ItemIcon::orderBy('id')->pluck('icon_ref')->all())->toBe($refs);
})->with([
    'variante' => [['50', '1089_2']],
    'code' => [['PainDEpice']],
    'référence partagée' => [['1096', '1096']],
]);

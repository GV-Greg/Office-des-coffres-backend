<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Référentiel d'icônes enrichi (décisions de Greg, 13/12/2026).
     *
     * `icon_ref` remplace `game_item_id` : ce qui reste de l'adresse de l'image une fois la partie commune retirée
     * (base du CDN, `item`, `.png`) : `1089`, `1089_2` (variante), `PainDEpice` (image sans numéro). Elle n'est PAS
     * unique : plusieurs items partagent une icône. Deux noms anglais s'ajoutent (`name_en`, `name_en_plural`), chacun
     * unique comme les deux noms français ; l'unicité croisée des quatre colonnes est tenue par `ItemIcon::nameRules()`.
     *
     * Conversion en place, en quatre temps : la colonne est ajoutée, chaque ligne reçoit son numéro en texte, puis
     * l'ancienne colonne est retirée et la nouvelle devient obligatoire. Les deux contrôles lèvent une erreur AVANT
     * tout retrait : `game_item_id` n'est jamais perdu pour une ligne sans référence. Chaque temps est gardé : une
     * migration interrompue se relance et reprend où elle s'était arrêtée.
     *
     * Table hors taxinomie données-utilisateur : aucun lien vers un compte ou un personnage.
     */
    public function up(): void
    {
        // MariaDB n'annule pas un ALTER : arrêtée au milieu, la migration laisse la table à moitié convertie. Chaque
        // temps regarde donc où en est la table avant d'agir, et la migration se relance jusqu'au bout.
        $hasOld = Schema::hasColumn('item_icons', 'game_item_id');

        // Rien n'est encore touché : un numéro nul ne donnerait pas une référence admise.
        if ($hasOld && DB::table('item_icons')->where('game_item_id', '<', 1)->exists()) {
            throw new RuntimeException('item_icons : une ligne a un game_item_id inférieur à 1. Corrigez-la, puis relancez la migration.');
        }

        // 1. Les nouvelles colonnes, une par une.
        foreach (['icon_ref' => 40, 'name_en' => 150, 'name_en_plural' => 150] as $column => $length) {
            if (! Schema::hasColumn('item_icons', $column)) {
                Schema::table('item_icons', function (Blueprint $table) use ($column, $length) {
                    $definition = $table->string($column, $length)->nullable();
                    if ($column !== 'icon_ref') {
                        $definition->unique();
                    }
                });
            }
        }

        // 2. Chaque ligne reçoit son numéro en texte.
        if ($hasOld) {
            foreach (DB::table('item_icons')->orderBy('id')->get(['id', 'game_item_id']) as $row) {
                DB::table('item_icons')->where('id', $row->id)->update(['icon_ref' => (string) $row->game_item_id]);
            }
        }
        if (DB::table('item_icons')->whereNull('icon_ref')->exists()) {
            throw new RuntimeException('item_icons : une ligne est sans référence. La conversion s\'arrête ; game_item_id, s\'il est encore là, n\'est pas retiré.');
        }

        // 3. L'ancienne colonne et son index unique sont retirés (deux temps : SQLite refuse de retirer une colonne indexée).
        if ($hasOld) {
            if (Schema::hasIndex('item_icons', ['game_item_id'], 'unique')) {
                Schema::table('item_icons', function (Blueprint $table) {
                    $table->dropUnique(['game_item_id']);
                });
            }
            Schema::table('item_icons', function (Blueprint $table) {
                $table->dropColumn('game_item_id');
            });
        }

        // 4. La référence devient obligatoire (sans effet si elle l'est déjà), avec un index simple.
        Schema::table('item_icons', function (Blueprint $table) {
            $table->string('icon_ref', 40)->nullable(false)->change();
        });
        if (! Schema::hasIndex('item_icons', ['icon_ref'])) {
            Schema::table('item_icons', function (Blueprint $table) {
                $table->index('icon_ref');
            });
        }
    }

    /**
     * Revenir en arrière n'est possible que si chaque référence est un numéro seul et qu'aucun numéro n'est partagé :
     * l'ancienne table ne sait ranger ni variante, ni code, ni icône commune à deux items. Sinon : erreur, rien n'est
     * touché. Les noms anglais sont perdus (l'ancienne table n'en avait pas).
     */
    public function down(): void
    {
        $refs = DB::table('item_icons')->pluck('icon_ref');

        if ($refs->contains(fn ($ref) => ! ctype_digit((string) $ref))) {
            throw new RuntimeException('item_icons : une référence à variante ou à code ne tient pas dans game_item_id. Retour en arrière refusé.');
        }
        if ($refs->unique()->count() !== $refs->count()) {
            throw new RuntimeException('item_icons : deux lignes partagent une référence, game_item_id était unique. Retour en arrière refusé.');
        }

        if (! Schema::hasColumn('item_icons', 'game_item_id')) {
            Schema::table('item_icons', function (Blueprint $table) {
                $table->unsignedInteger('game_item_id')->nullable()->after('item_name_plural');
            });
        }
        foreach (DB::table('item_icons')->orderBy('id')->get(['id', 'icon_ref']) as $row) {
            DB::table('item_icons')->where('id', $row->id)->update(['game_item_id' => (int) $row->icon_ref]);
        }

        Schema::table('item_icons', function (Blueprint $table) {
            $table->unsignedInteger('game_item_id')->nullable(false)->change();
            $table->unique('game_item_id');
        });
        Schema::table('item_icons', function (Blueprint $table) {
            $table->dropIndex(['icon_ref']);
            $table->dropUnique(['name_en']);
            $table->dropUnique(['name_en_plural']);
        });
        Schema::table('item_icons', function (Blueprint $table) {
            $table->dropColumn(['icon_ref', 'name_en', 'name_en_plural']);
        });
    }
};

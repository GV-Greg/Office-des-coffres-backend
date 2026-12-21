<?php

use Database\Seeders\AnimActivityTypeSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Deux niveaux d'interrupteur dans la même table : `parent_id` dit de quelle entrée de menu dépend une ligne. Vide pour une entrée
     * de menu (`decode`, `rewards`, `carrousel`) ; les types d'épreuves du Carrousel pointeront vers `carrousel`.
     *
     * Supprimer une entrée de menu qui a des lignes dépendantes est refusé par la base : vider le lien ferait d'un type d'épreuve une
     * entrée de menu.
     *
     * Sème ensuite le type « carrousel », né INACTIF (idempotent via firstOrCreate).
     */
    public function up(): void
    {
        Schema::table('anim_activity_types', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('is_active')->constrained('anim_activity_types');
        });

        (new AnimActivityTypeSeeder)->run();
    }

    public function down(): void
    {
        Schema::table('anim_activity_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
        });
    }
};

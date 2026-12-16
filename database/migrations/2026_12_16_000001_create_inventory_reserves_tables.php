<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Réserves du Bilan des stocks (16/12/2026) : un nom et des quantités mises de côté, une ligne par réserve, UNE TABLE PAR NIVEAU,
     * chacune avec sa vraie clé étrangère (comme les réglages d'inventaire).
     *
     * AXES EN CLAIR (propriétaire, état, version), CONTENU CHIFFRÉ (nom, objets, quantités : EncryptedModuleData). `MEDIUMTEXT` : une
     * réserve de 300 objets dépasse ce qu'un `TEXT` tient une fois chiffré.
     *
     *  - personnage : catégorie A, la réserve disparaît avec lui (cascade) ;
     *  - ville, province : catégorie C, rattachées au POSTE. Aucune colonne d'auteur : l'Office n'enregistre pas qui a créé ou modifié une
     *    réserve, la politique §3 le dit. Ne pas en ajouter une sans changer ce texte.
     *
     * 🔴 Une réserve se désactive, elle ne se supprime pas : aucune route ne l'efface.
     *
     * `reserves` sur les deux registres : la copie des réserves au moment de l'inscription. NULL = l'inscription n'en dit rien (toutes
     * celles d'avant) ; liste vide = aucune réserve notée ce jour-là.
     */
    public function up(): void
    {
        Schema::create('character_inventory_reserves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('character_id')->constrained()->cascadeOnDelete();
            $this->contents($table);
        });
        Schema::create('city_inventory_reserves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('city_id')->constrained('rk_cities');
            $this->contents($table);
        });
        Schema::create('province_inventory_reserves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('province_id')->constrained('rk_provinces');
            $this->contents($table);
        });

        foreach (['city_inventory_snapshots', 'province_inventory_snapshots'] as $registry) {
            Schema::table($registry, function (Blueprint $table) {
                $table->mediumText('reserves')->nullable()->after('payload');   // chiffré : noms, objets et quantités
            });
        }
    }

    public function down(): void
    {
        foreach (['city_inventory_snapshots', 'province_inventory_snapshots'] as $registry) {
            Schema::table($registry, fn (Blueprint $table) => $table->dropColumn('reserves'));
        }
        Schema::dropIfExists('province_inventory_reserves');
        Schema::dropIfExists('city_inventory_reserves');
        Schema::dropIfExists('character_inventory_reserves');
    }

    private function contents(Blueprint $table): void
    {
        $table->mediumText('payload');                      // chiffré : nom, objets et quantités
        $table->boolean('active')->default(true);           // false = désactivée, jamais supprimée
        $table->unsignedInteger('version')->default(1);     // écriture à version : 409 si un autre appareil a écrit entre-temps
        $table->timestamps();
    }
};

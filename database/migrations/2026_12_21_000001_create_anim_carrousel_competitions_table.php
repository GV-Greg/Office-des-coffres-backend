<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Le Carrousel — la compétition créée par un personnage (le Tenant). Toujours avec un compte : aucune colonne du mode sans compte.
     *
     * ⚠️ **Catégorie C, nullOnDelete** : la compétition survit à la suppression du personnage ou du compte. `AccountDeletion` la clôt
     * d'abord, puis la base vide `character_id`. Le nom du Tenant n'est JAMAIS recopié ici : il se lit sur son personnage.
     *
     * Le lieu est gardé en propre (royaume, et au choix province puis ville). Rien n'est chiffré : tout ce que porte la table est montré
     * sur la page partagée. `status` est un texte et non une liste fermée en base : un état de plus n'y demandera pas de migration lourde.
     * `created_at` et `closed_at` sont les deux dates que lit le journal d'administration.
     */
    public function up(): void
    {
        Schema::create('anim_carrousel_competitions', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 20)->unique();
            $table->string('name', 190);
            $table->foreignId('character_id')->nullable()->constrained()->nullOnDelete(); // catégorie C
            $table->foreignId('kingdom_id')->nullable()->constrained('rk_kingdoms')->nullOnDelete();
            $table->foreignId('province_id')->nullable()->constrained('rk_provinces')->nullOnDelete();
            $table->foreignId('city_id')->nullable()->constrained('rk_cities')->nullOnDelete();
            $table->text('setting')->nullable(); // le décor : texte brut, 2 000 caractères au plus
            $table->string('status', 20)->default('open');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'closed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('anim_carrousel_competitions');
    }
};

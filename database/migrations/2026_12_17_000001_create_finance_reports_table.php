<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Registre financier (17/12/2026) : les comptes d'un jour d'une province, inscrits par son bailli.
     *
     * AXES EN CLAIR (province, jour), CONTENU CHIFFRÉ (comptes analysés, totaux, trésorerie, cheptel) par EncryptedModuleData.
     * Jamais le texte collé ni les « Derniers événements » : ils portent des noms de personnages tiers.
     *
     * ⚠️ `character_id` en nullOnDelete, catégorie C (donnees-utilisateur.md) : à la suppression du personnage, le bilan RESTE
     * (mémoire de la province) et seul le lien vers son auteur est coupé, par la base. Ne pas « harmoniser » en cascade.
     *
     * 🔴 Ajout seul : un bilan ne se supprime jamais, il se REMPLACE. « Un seul bilan actif par province et par jour » est tenu
     * PAR LA BASE, comme `mine_reports` : `active` vaut 1 pour le bilan en vigueur et NULL pour un bilan remplacé ; l'index unique
     * (province_id, reported_on, active) ignore les NULL (MariaDB comme SQLite). Jamais `false` au lieu de NULL.
     *
     * `payload` reste un TEXT : FinanceReportDocument borne le contenu sous 36 000 octets de clair (EncryptedColumnCapacityTest).
     */
    public function up(): void
    {
        Schema::create('finance_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('province_id')->constrained('rk_provinces');
            $table->date('reported_on');                          // jour du bilan, lu dans le collage
            $table->foreignId('character_id')->nullable()->constrained()->nullOnDelete();
            $table->text('payload');                              // chiffré : comptes, totaux, trésorerie, cheptel
            $table->boolean('active')->nullable()->default(true); // 1 = en vigueur, NULL = remplacé
            $table->foreignId('replaced_by_id')->nullable()->constrained('finance_reports');
            $table->timestamp('replaced_at')->nullable();
            $table->timestamps();
            $table->unique(['province_id', 'reported_on', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_reports');
    }
};

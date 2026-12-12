<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Colonnes chiffrées qui reçoivent du texte collé (12/12/2026, corrections du contrôleur, lot 4, Q13 du fil
     * corrections-controleur) : table => [colonne => nullable].
     *
     * Une valeur chiffrée pèse ≈ 1,78 × son clair + 175 octets (AES-256-CBC, enveloppe JSON, base64). Un `TEXT`
     * (65 535 octets) ne tient donc que ≈ 36 000 octets de clair, alors que la validation laisse passer 200 000
     * caractères : un long collage donnait une erreur 500 en production. `MEDIUMTEXT` (16 Mo) tient ≈ 9 Mo de clair.
     * Les cinq autres colonnes chiffrées (code de coffre, e-mails, liste de surveillance, naissances) sont bornées
     * par leur validation : elles restent en `TEXT` (voir `CheckModuleData::ENCRYPTED_COLUMNS`).
     *
     * Les valeurs chiffrées ne sont pas touchées. SQLite (tests) ne borne pas un `TEXT` : seule MariaDB éprouve cette migration.
     */
    private const COLUMNS = [
        'mine_reports' => ['payload' => false],
        'customs_reports' => ['payload' => false],
        'character_inventory_settings' => ['inventory' => true],
        'city_inventory_settings' => ['inventory' => true],
        'province_inventory_snapshots' => ['payload' => false],
        'city_inventory_snapshots' => ['payload' => false],
    ];

    public function up(): void
    {
        $this->change('mediumText');
    }

    /** Revenir à `TEXT` échoue (sans rien perdre) si une valeur dépasse déjà 65 535 octets : c'est voulu. */
    public function down(): void
    {
        $this->change('text');
    }

    private function change(string $type): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, function (Blueprint $table) use ($columns, $type) {
                foreach ($columns as $column => $nullable) {
                    // `change()` redit TOUS les attributs de la colonne : sans `nullable()`, une colonne facultative deviendrait obligatoire.
                    $definition = $table->{$type}($column);
                    if ($nullable) {
                        $definition->nullable();
                    }
                    $definition->change();
                }
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Annonces de maintenance relayées sur Discord (05/12/2026) : le suivi des deux messages, « début » et « fin ».
     * `*_notified_at` : envoyé (jamais deux fois) ; `*_attempted_at` : premier essai en attente d'une réussite ;
     * `end_held_at` : message de fin retenu parce que l'Office était encore en maintenance à l'heure prévue.
     */
    public function up(): void
    {
        Schema::table('site_announcements', function (Blueprint $table) {
            $table->dateTime('start_attempted_at')->nullable();
            $table->dateTime('start_notified_at')->nullable();
            $table->dateTime('end_held_at')->nullable();
            $table->dateTime('end_attempted_at')->nullable();
            $table->dateTime('end_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_announcements', function (Blueprint $table) {
            $table->dropColumn(['start_attempted_at', 'start_notified_at', 'end_held_at', 'end_attempted_at', 'end_notified_at']);
        });
    }
};

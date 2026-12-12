<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Trace d'envoi de `policy:notify` PAR DESTINATAIRE (12/12/2026, corrections du contrôleur, lot 4, `04` § 5 : « une trace
     * par destinataire, table en catégorie A »). Une ligne = une entrée du journal de la politique et un compte.
     *
     * Elle remplace la trace unique écrite APRÈS la boucle d'envoi : une interruption permettait un second envoi, et un
     * échec total ou partiel bloquait toute relance. La ligne est RÉSERVÉE (`sent_at` nul) avant l'envoi, confirmée après,
     * effacée si l'envoi échoue : aucun compte ne reçoit deux fois, et une relance ne sert que les comptes non servis.
     *
     * Catégorie A : elle disparaît avec le compte (FK `cascadeOnDelete`), et au plus tard 30 jours après la clôture de
     * l'entrée (`policy:prune-recipients`). Hors de l'export art. 20
     * (trace d'exploitation sans contenu). `policy_notifications` reste la trace PAR ENTRÉE : écrite une fois tous les
     * comptes servis, elle seule ferme l'entrée.
     */
    public function up(): void
    {
        Schema::create('policy_notification_recipients', function (Blueprint $table) {
            $table->id();
            $table->string('entry_id', 100);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('sent_at')->nullable(); // nul = réservée avant l'envoi (envoi interrompu s'il le reste)
            $table->unique(['entry_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_notification_recipients');
    }
};

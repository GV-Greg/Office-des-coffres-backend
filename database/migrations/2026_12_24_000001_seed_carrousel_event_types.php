<?php

use App\Models\AnimActivityType;
use Database\Seeders\AnimActivityTypeSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Les quatre types d'épreuve du Carrousel, rattachés à `carrousel` et nés INACTIFS (idempotent via firstOrCreate). */
    public function up(): void
    {
        (new AnimActivityTypeSeeder)->run();
    }

    public function down(): void
    {
        AnimActivityType::whereIn('key', AnimActivityTypeSeeder::EVENT_TYPES)->delete();
    }
};

<?php

namespace App\Console\Commands;

use App\Support\MaintenanceNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class NotifyMaintenanceAnnouncements extends Command
{
    protected $signature = 'announcements:notify';

    protected $description = 'Signale sur Discord le début et la fin des maintenances annoncées (planifiée chaque minute).';

    public function handle(MaintenanceNotifier $notifier): int
    {
        // Entre le déploiement et `migrate`, le cron tourne déjà : se taire plutôt qu'échouer chaque minute.
        if (! Schema::hasColumn('site_announcements', 'end_notified_at')) {
            return self::SUCCESS;
        }

        $notifier->run(Carbon::now());

        return self::SUCCESS;
    }
}

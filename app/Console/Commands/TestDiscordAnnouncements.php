<?php

namespace App\Console\Commands;

use App\Support\DiscordTech;
use Illuminate\Console\Command;

/** Envoie tout de suite un message d'essai sur le salon technique, pour vérifier le webhook. */
class TestDiscordAnnouncements extends Command
{
    protected $signature = 'announcements:discord-test';

    protected $description = 'Envoie un message d\'essai sur le salon Discord des annonces techniques.';

    public function handle(): int
    {
        $failure = DiscordTech::send(trans('announcements.discord.test', [], 'fr'));

        if ($failure !== null) {
            $this->error(trans('announcements.discord.test_failed', ['cause' => $failure], 'fr'));

            return self::FAILURE;
        }

        $this->info(trans('announcements.discord.test_sent', [], 'fr'));

        return self::SUCCESS;
    }
}

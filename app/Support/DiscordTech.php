<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Salon Discord des annonces techniques. L'adresse du webhook vaut un mot de passe : elle n'est jamais affichée ni
 * journalisée. Les messages d'exception du client HTTP la contiennent, d'où le seul nom de la classe dans la cause.
 */
class DiscordTech
{
    public static function configured(): bool
    {
        return self::webhook() !== '';
    }

    /** Null : message envoyé. Sinon la cause de l'échec, sans l'adresse. Ne lève jamais d'exception. */
    public static function send(string $content): ?string
    {
        if (! self::configured()) {
            return 'variable DISCORD_TECH_WEBHOOK_URL absente';
        }

        try {
            // `parse` vide : un « @everyone » écrit dans une annonce ne notifie personne.
            $response = Http::connectTimeout(3)->timeout(5)
                ->post(self::webhook(), ['content' => $content, 'allowed_mentions' => ['parse' => []]]);
        } catch (Throwable $e) {
            return 'connexion impossible ('.class_basename($e).')';
        }

        return $response->successful() ? null : 'réponse HTTP '.$response->status();
    }

    private static function webhook(): string
    {
        return trim((string) config('services.discord_tech.webhook_url'));
    }
}

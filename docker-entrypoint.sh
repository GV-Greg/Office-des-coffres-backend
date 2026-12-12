#!/bin/sh
set -e

cd /var/www/html

git config --global --add safe.directory /var/www/html 2>/dev/null || true

if [ ! -f vendor/autoload.php ]; then
    echo "Running composer install..."
    # Jamais de repli sur « composer update » : il réécrirait composer.lock.
    composer install --no-interaction --prefer-dist 2>&1 || {
        echo "ERREUR : « composer install » a échoué (réseau ? composer.lock ?)." >&2
        echo "Rien n'a été modifié. Corrigez la cause puis relancez le conteneur." >&2
        exit 1
    }
fi

if [ -z "$(grep '^APP_KEY=base64:' .env 2>/dev/null)" ]; then
    echo "Generating APP_KEY..."
    # Première installation seulement (aucune clé dans le .env, d'où la condition ci-dessus). `.env.example` déclare APP_ENV=production,
    # où key:generate est refusée : l'environnement n'est changé que pour cette commande, jamais dans le fichier.
    APP_ENV=local php artisan key:generate --force
fi

echo "Running migrations..."
php artisan migrate --force --no-interaction

KINGDOM_COUNT=$(php artisan tinker --execute="echo \App\Models\Kingdom::count();" 2>/dev/null | grep -oE '[0-9]+' | tail -1)
if [ -z "$KINGDOM_COUNT" ] || [ "$KINGDOM_COUNT" = "0" ]; then
    echo "Map data empty, seeding..."
    php artisan db:seed --class=Database\\Seeders\\MapSeeder --force
fi

USER_COUNT=$(php artisan tinker --execute="echo \App\Models\User::count();" 2>/dev/null | grep -oE '[0-9]+' | tail -1)
if [ -z "$USER_COUNT" ] || [ "$USER_COUNT" = "0" ]; then
    echo "No users, seeding..."
    php artisan db:seed --class=Database\\Seeders\\UserSeeder --force
fi

echo "Publishing Spatie Permission config..."
php artisan vendor:publish --provider="Spatie\Permission\PermissionServiceProvider" 2>/dev/null || true

echo "Clearing caches..."
php artisan config:clear
php artisan route:clear

echo "Starting Laravel server on :8000..."
exec php artisan serve --host=0.0.0.0 --port=8000

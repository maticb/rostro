#!/bin/sh
set -eu

if [ ! -f .env ]; then
    cp .env.example .env
fi

composer install --no-interaction --prefer-dist --no-progress
php docker/prepare-reverb.php
npm ci --no-fund --no-audit --ignore-scripts
npm run build

if grep -q '^APP_KEY=[[:space:]]*$' .env; then
    php artisan key:generate
fi

php artisan migrate --seed --no-interaction

# Keep Compose overrides (including the mapped WebSocket port) in the PHP process.
exec php artisan serve --host=0.0.0.0 --port=8000 --no-reload

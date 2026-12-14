#!/bin/sh
set -e

if [ -f /app/composer.json ] && [ ! -f /app/vendor/autoload.php ]; then
    composer install --no-interaction --prefer-dist --no-progress
fi

exec "$@"

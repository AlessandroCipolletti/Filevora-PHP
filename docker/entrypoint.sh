#!/bin/sh
# Installs Composer dependencies into the container's own vendor volume when they are missing
# or older than composer.json / composer.lock, then runs the requested command.
set -e
cd /app

if [ ! -f vendor/autoload.php ] || [ composer.json -nt vendor/autoload.php ] || { [ -f composer.lock ] && [ composer.lock -nt vendor/autoload.php ]; }; then
    composer install --prefer-dist --no-progress
fi

exec "$@"

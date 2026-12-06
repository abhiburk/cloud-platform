#!/bin/sh
# Caches configuration, routes, views and events from the container's environment, then runs the command.
# Never runs migrations: those are an explicit release step (docker compose run --rm release).
set -e
cd /var/www/html
php artisan optimize --no-interaction >/dev/null
exec "$@"

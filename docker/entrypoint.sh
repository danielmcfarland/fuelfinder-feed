#!/bin/sh
set -e

DB_DATABASE="${DB_DATABASE:-/data/fuelfinder.sqlite}"
mkdir -p "$(dirname "$DB_DATABASE")"
[ -f "$DB_DATABASE" ] || touch "$DB_DATABASE"

# Cache config and routes using this container's environment.
php artisan config:cache >/dev/null
php artisan route:cache >/dev/null

# Both containers start together: take turns migrating.
flock "$DB_DATABASE.migrate-lock" php artisan migrate --force --no-interaction

case "${1:-web}" in
  web)
    exec frankenphp php-server --listen ":${PORT:-8080}" --root public/
    ;;
  scheduler)
    case "${FETCH_ON_START:-true}" in
      true|1|yes) php artisan fuelfinder:fetch --if-empty || true ;;
    esac
    exec php artisan schedule:work
    ;;
  *)
    exec "$@"
    ;;
esac

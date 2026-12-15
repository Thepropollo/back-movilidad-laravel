#!/bin/sh
# Runs on every container start. The disk is fresh each time, so caches are rebuilt here.
set -e
php artisan config:cache
php artisan route:cache
php artisan migrate --force
exec frankenphp php-server --listen ":${PORT:-8080}" --root public/

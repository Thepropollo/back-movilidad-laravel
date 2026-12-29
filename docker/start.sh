#!/bin/sh
# Runs on every container start. The disk is fresh each time, so caches are rebuilt here.
set -e
php artisan config:cache
php artisan route:cache
php artisan migrate --force
# Adds permissions that are new in this release; never removes what the administrator changed.
php artisan db:seed --class=PermissionSeeder --force
# Demo accounts for the login buttons; creates only the missing ones.
php artisan db:seed --class=DemoAccountsSeeder --force
# Recent demo records, added once; never edits what is already stored.
php artisan db:seed --class=DemoRecordsSeeder --force
exec frankenphp php-server --listen ":${PORT:-8080}" --root public/

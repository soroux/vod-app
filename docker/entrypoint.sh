#!/usr/bin/env sh
set -e

cd /var/www/html

# Ensure key exists
if [ ! -f ".env" ]; then
  cp .env.example .env || true
fi

php artisan key:generate --force || true

# Storage link (serves HLS and uploads)
php artisan storage:link || true

# Cache warmup
php artisan config:cache || true
php artisan route:cache || true
php artisan view:cache || true

# Database migrations (idempotent)
php artisan migrate --force || true

exec "$@"



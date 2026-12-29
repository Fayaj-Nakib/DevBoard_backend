#!/bin/sh
set -e

cd /var/www

echo "==> Caching config / routes / views..."
php artisan config:cache
php artisan route:cache
php artisan view:cache

echo "==> Linking public/storage..."
# Attachment URLs are /storage/...; nginx serves them from public/storage, which must
# point at storage/app/public. The link is not in the image, so create it at start.
mkdir -p storage/app/public
chown www-data:www-data storage/app/public
php artisan storage:link --force

echo "==> Running migrations..."
php artisan migrate --force

echo "==> Deleting files of deleted attachments..."
php artisan attachments:purge || echo "attachments:purge failed; continuing"

echo "==> Starting PHP-FPM..."
php-fpm -D

echo "==> Starting Nginx..."
exec nginx -g "daemon off;"

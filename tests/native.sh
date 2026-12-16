#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
docker run --rm --network none --entrypoint sh \
    -e APP_ENV=testing -e APP_KEY="$(openssl rand -hex 16)" \
    -e DB_CONNECTION=sqlite -e DB_DATABASE=/tmp/native.sqlite -e LOG_LEVEL=error \
    -v "$PWD/app/Financial:/var/www/html/app/Financial:ro" \
    -v "$PWD/tests/native.php:/var/www/html/native.php:ro" \
    fireflyiii/core:version-6.7.20 -ec '
        touch "$DB_DATABASE"
        php artisan migrate --seed --force -q
        php artisan system:create-first-user native@example.org -q
        php -d zend.assertions=1 -d assert.exception=1 native.php
    '

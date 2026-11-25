#!/bin/sh
set -eu
cd /app
composer config repositories.nova path /extension
composer require --no-interaction inspace/nova-statamic-addon:@dev
php artisan key:generate --force
php artisan migrate --force
php please make:user editor@example.test --name=Editor --password="$NOVA_LOCAL_PASSWORD" --super --no-interaction
chown -R application:application storage bootstrap/cache content users database
sh /extension/dev/example.sh

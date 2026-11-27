#!/bin/sh
set -eu
cd /preview
umask 022
test -f /app/vendor/autoload.php
ln -sfn /app/composer.lock composer.lock
if [ ! -f .env ]; then
    cp -R /app/bootstrap /app/app /app/config /app/routes /app/users /app/resources /app/public /app/composer.json /app/artisan /app/please .
    ln -sfn /app/vendor vendor
    mkdir -p storage/framework/cache/data storage/framework/views storage/framework/sessions storage/logs
    mkdir -p content/collections/inspectiegids/nl content/collections/inspectiegids/en
    cp /extension/dev/demo/content/collections/inspectiegids.yaml content/collections/
    printf '\nsites: [nl, en]\n' >>content/collections/inspectiegids.yaml
    cp /extension/dev/demo/content/collections/inspectiegids/inspectieverslag.md content/collections/inspectiegids/nl/
    cp /extension/dev/inspection-report.md content/collections/inspectiegids/en/
    cat > resources/sites.yaml <<'SITES'
nl:
  name: Nederlands
  url: 'http://localhost:18754/'
  locale: nl
en:
  name: English
  url: 'http://localhost:18754/en/'
  locale: en
SITES
    mkdir -p config/statamic
    printf '%s\n' "<?php return ['multisite'=>true];" > config/statamic/system.php
    install -m 600 /app/.env .env.pending
    chown -R application:application /preview
    mv .env.pending .env
fi

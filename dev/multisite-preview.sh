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

# Add the propagated tree to existing bilingual preview volumes as well.
if [ ! -f content/collections/inspectieroutes.yaml ]; then
    mkdir -p content/collections/inspectieroutes/nl content/collections/inspectieroutes/en resources/blueprints/collections/inspectieroutes
    cp resources/blueprints/collections/inspectiegids/verslag.yaml resources/blueprints/collections/inspectieroutes/
    sed 's/128173cd-78e6-4a45-bf9a-000000000011/75d4da63-3121-4d0d-a49b-8887ae1ccd12/' /extension/dev/demo/content/collections/inspectiegids/inspectieverslag.md >content/collections/inspectieroutes/nl/werkgebied.md
    sed -e 's/128173cd-78e6-4a45-bf9a-000000000011/75d4da63-3121-4d0d-a49b-8887ae1ccd12/' -e 's/c61583b8-0d4b-490b-afed-63fecc180ae7/53100c5b-e9fb-476b-b3cf-bbe2137668e7/' /extension/dev/inspection-report.md >content/collections/inspectieroutes/en/service-area.md
    chown -R application:application content/collections/inspectieroutes resources/blueprints/collections/inspectieroutes
    install -o application -g application -m 644 /extension/dev/inspectieroutes.yaml content/collections/inspectieroutes.yaml
    su -s /bin/sh application -c "cd /preview && php artisan cache:clear"
fi

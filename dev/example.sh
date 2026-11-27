#!/bin/sh
set -eu
cd /app
mkdir -p resources/blueprints/collections/services content/collections/services
cp /extension/dev/services.yaml content/collections/services.yaml
cp /extension/dev/service.yaml resources/blueprints/collections/services/service.yaml
cp /extension/dev/example.md content/collections/services/example.md
cp -n /extension/dev/consultation.md content/collections/services/consultation.md
cp /extension/dev/nova-service.antlers.html resources/views/nova-service.antlers.html
cp /extension/dev/nova-service-layout.antlers.html resources/views/nova-service-layout.antlers.html
cp -Rn /extension/dev/demo/public/. public/
# Register new collection handles before the Stache scans entries for their blueprints.
cp -n /extension/dev/demo/content/collections/*.yaml content/collections/
su -s /bin/sh application -c 'php please stache:clear'
cp -Rn /extension/dev/demo/content/. content/
cp -Rn /extension/dev/demo/resources/. resources/
chown -R application:application content resources/blueprints public/assets/nova-fixtures
su -s /bin/sh application -c 'php please stache:clear && php /extension/dev/pages-tree.php && php please stache:warm'

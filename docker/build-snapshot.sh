#!/bin/bash
# Image build step: runs first boot's store provisioning against a throwaway MariaDB, so the image
# carries the store under /opt/alondra/snapshot and first boot needs nothing from wordpress.org.
set -euo pipefail

apt-get update
apt-get install -y --no-install-recommends mariadb-server

mkdir -p /run/mysqld
mariadb-install-db --user=root --datadir=/tmp/snapshot-db > /dev/null
mariadbd --user=root --datadir=/tmp/snapshot-db --bind-address=127.0.0.1 --skip-name-resolve --skip-log-bin &
until mariadb-admin ping --silent; do sleep 1; done
mariadb -e "CREATE DATABASE wordpress; CREATE USER 'wordpress'@'%' IDENTIFIED BY 'wordpress'; GRANT ALL ON wordpress.* TO 'wordpress'@'%';"

# What the wordpress image's own entrypoint does on first start, minus the salts: nothing the
# snapshot keeps depends on them.
cp -a /usr/src/wordpress/. /var/www/html/
cp /usr/src/wordpress/wp-config-docker.php /var/www/html/wp-config.php
# WP-CLI runs as www-data. The source keeps the wordpress image's www-data uid (33), not the 1000
# the base stage moved it to.
chown -R www-data:www-data /var/www/html

WORDPRESS_DB_HOST=127.0.0.1 WORDPRESS_DB_USER=wordpress WORDPRESS_DB_PASSWORD=wordpress WORDPRESS_DB_NAME=wordpress \
    /usr/local/bin/wp-entrypoint.sh --snapshot

mariadb-admin shutdown

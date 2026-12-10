#!/bin/bash
export XDEBUG_MODE=off
VERSION='latest'
if [ -n "$1" ]; then
    VERSION=$1
fi
PLUGIN=/var/www/html/wp-content/plugins/alondra
# This runs as root on a bind mount of the host checkout: anything it writes there must belong to
# the checkout's owner, or the host cannot change or delete it without sudo.
OWNER="$(stat -c %u:%g "$PLUGIN")"
# WP-CLI loads the store, so it runs as www-data like every other WP-CLI call in the container.
SCAFFOLD="$(runuser -u www-data -- mktemp -d)"

# Earlier versions scaffolded into the plugin itself and left these behind, owned by root.
rm -rf "${PLUGIN:?}/.circleci" "${PLUGIN:?}/bin" "${PLUGIN:?}/tests/test-sample.php"

runuser -u www-data -- wp scaffold plugin-tests alondra --dir="$SCAFFOLD" --force

# Add WooCommerce, and rerun the SDK's start.php: PHPUnit's early vendor/autoload.php ran it before ABSPATH existed.
sed -i '/require dirname( dirname( __FILE__ ) ) . \x27\/alondra.php\x27;/c\require \x27load-wc.php\x27;\nrequire dirname( dirname( __FILE__ ) ) . \x27/vendor/freemius/wordpress-sdk/start.php\x27;\nrequire dirname( dirname( __FILE__ ) ) . \x27/alondra.php\x27;' "$SCAFFOLD/tests/bootstrap.php"
cp "$SCAFFOLD/tests/bootstrap.php" "$PLUGIN/tests/bootstrap.php"
chown "$OWNER" "$PLUGIN/tests/bootstrap.php"

"$SCAFFOLD/bin/install-wp-tests.sh" wordpress_test root "${MARIADB_ROOT_PASSWORD}" "${WORDPRESS_DB_HOST}" "${VERSION}"
status=$?

rm -rf "$SCAFFOLD"
exit $status

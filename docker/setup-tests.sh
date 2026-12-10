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
# WP-CLI 3 writes the plugin's path as dirname( __DIR__ ), earlier releases as dirname( dirname( __FILE__ ) ).
sed -E -i 's#^\s*require dirname\( (dirname\( __FILE__ \)|__DIR__) \) \. \x27/alondra\.php\x27;#require \x27load-wc.php\x27;\nrequire dirname( __DIR__ ) . \x27/vendor/freemius/wordpress-sdk/start.php\x27;\nrequire dirname( __DIR__ ) . \x27/alondra.php\x27;#' "$SCAFFOLD/tests/bootstrap.php"
if ! grep -q "load-wc.php" "$SCAFFOLD/tests/bootstrap.php"; then
    echo "❌ The scaffolded tests/bootstrap.php has no line loading alondra.php to rewrite."
    rm -rf "$SCAFFOLD"
    exit 1
fi
cp "$SCAFFOLD/tests/bootstrap.php" "$PLUGIN/tests/bootstrap.php"
chown "$OWNER" "$PLUGIN/tests/bootstrap.php"

"$SCAFFOLD/bin/install-wp-tests.sh" wordpress_test root "${MARIADB_ROOT_PASSWORD}" "${WORDPRESS_DB_HOST}" "${VERSION}"
status=$?

rm -rf "$SCAFFOLD"
exit $status

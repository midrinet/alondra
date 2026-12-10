#!/bin/bash

# The store provision_store builds, saved at image build time by `wp-entrypoint.sh --snapshot`
# (docker/build-snapshot.sh) so first boot restores it instead of downloading from wordpress.org.
SNAPSHOT_DIR=/opt/alondra/snapshot
# Stands for the site URL in the snapshot's dump; restore_store replaces it with WP_URL.
SNAPSHOT_URL=http://alondra-snapshot.invalid

# Everything provision_store reads besides WP_URL, hashed: a snapshot is restored only into the
# store it would have built, so a leg on another WooCommerce version provisions as before.
store_inputs() {
    local name
    for name in WP_LOCALE WP_THEME WP_PLUGINS WP_ADMIN_USER WP_ADMIN_PASSWORD WP_ADMIN_EMAIL \
        WORDPRESS_TABLE_PREFIX WC_STORE_NAME WC_STORE_TAGLINE WC_STORE_ADDRESS WC_STORE_ADDRESS_2 \
        WC_STORE_CITY WC_STORE_POSTCODE WC_DEFAULT_COUNTRY WC_CURRENCY WC_CURRENCY_POSITION \
        WC_PRICE_THOUSAND_SEPARATOR WC_PRICE_DECIMAL_SEPARATOR WC_WEIGHT_UNIT WC_DIMENSION_UNIT \
        WC_SHIPPING_ZONE_METHOD_ID WC_SHIPPING_ZONE_METHOD_SETTINGS; do
        printf '%s=%s\n' "$name" "${!name}"
    done | sha256sum | cut -d ' ' -f 1
}

# WP-CLI runs as the web server's user: anything it writes as root (this month's uploads folder, a
# plugin, a log) is a file the site itself can no longer write to.
wp() {
    runuser -u www-data -- /usr/local/bin/wp "$@"
}

get_pkg_and_version() {
    IFS=':' read -r pkg version <<< "$1"
    if [ -n "${version}" ]; then
        version=" --version=${version}"
    fi
    echo "${pkg}${version}"
}

# WordPress, WooCommerce, the theme and the store settings: everything first boot does that
# depends neither on the bind-mounted plugins nor on the site URL beyond `wp core install`.
provision_store() {
    # Run WordPress installation wizard
    wp core install \
    --url="${WP_URL}" \
    --title="${WC_STORE_NAME}" \
    --admin_user="${WP_ADMIN_USER}" \
    --admin_password="${WP_ADMIN_PASSWORD}" \
    --admin_email="${WP_ADMIN_EMAIL}" \
    --locale="${WP_LOCALE}" \
    --skip-email

    # Install plugins
    wp plugin deactivate --all

    if [ -n "${WP_PLUGINS}" ]; then
        IFS=',' read -ra plugins <<< "${WP_PLUGINS}"
        for plugin in "${plugins[@]}"; do
            plugin_version=$(get_pkg_and_version "${plugin}")
            wp plugin install $plugin_version --activate
        done
    fi

    # Check if WooCommerce is installed and run the setup script
    if ! wp plugin is-active woocommerce; then
        echo "❌ WooCommerce is not installed"
        exit 1
    fi

   # Install theme
    if [ -n "${WP_THEME}" ]; then
        IFS=',' read -ra themes <<< "${WP_THEME}"
        for theme in "${themes[@]}"; do
            theme_version=$(get_pkg_and_version "${theme}")
            wp theme install $theme_version --activate
        done
    fi

    # Setup WordPress options
    # blogname is already written by `wp core install --title`; the tagline has no such flag.
    wp option update blogdescription "${WC_STORE_TAGLINE}"
    wp option update permalink_structure '/%postname%/'

    # Setup WooCommerce options
    wp option update woocommerce_store_address "${WC_STORE_ADDRESS}"
    wp option update woocommerce_store_address_2 "${WC_STORE_ADDRESS_2}"
    wp option update woocommerce_store_city "${WC_STORE_CITY}"
    wp option update woocommerce_default_country "${WC_DEFAULT_COUNTRY}"
    wp option update woocommerce_store_postcode "${WC_STORE_POSTCODE}"
    wp option update woocommerce_currency "${WC_CURRENCY}"
    wp option update woocommerce_currency_pos "${WC_CURRENCY_POSITION}"
    wp option update woocommerce_price_thousand_sep "${WC_PRICE_THOUSAND_SEPARATOR}"
    wp option update woocommerce_price_decimal_sep "${WC_PRICE_DECIMAL_SEPARATOR}"
    # WooCommerce takes both unit defaults from its US locale table whatever the store country is,
    # so a Madrid shop renders lbs and inches on every product page until these are written.
    wp option update woocommerce_weight_unit "${WC_WEIGHT_UNIT}"
    wp option update woocommerce_dimension_unit "${WC_DIMENSION_UNIT}"

    # WC_Install adds both of these as 'yes'. store_pages_only is inert while coming_soon is
    # 'no', but it is the mode the site-visibility screen still shows as the stored sub-choice.
    wp option update woocommerce_coming_soon no
    wp option update woocommerce_store_pages_only no

    wp wc shipping_zone_method create 0 --method_id="${WC_SHIPPING_ZONE_METHOD_ID}" --settings="${WC_SHIPPING_ZONE_METHOD_SETTINGS}" --user=admin
}

save_snapshot() {
    mkdir -p "$SNAPSHOT_DIR" || exit 1
    # Through a file www-data can write, then moved into the root-owned snapshot folder.
    local dump
    dump="$(runuser -u www-data -- mktemp)" || exit 1
    wp db export "$dump" || exit 1
    mv "$dump" "$SNAPSHOT_DIR/store.sql" || exit 1
    cp -a wp-content "$SNAPSHOT_DIR/" || exit 1
    store_inputs > "$SNAPSHOT_DIR/inputs"
}

restore_store() {
    cp -a "$SNAPSHOT_DIR/wp-content/." wp-content/ || exit 1
    wp db import "$SNAPSHOT_DIR/store.sql" || exit 1
    # --all-tables: WooCommerce's own tables are not registered with $wpdb.
    wp search-replace --all-tables --report-changed-only "$SNAPSHOT_URL" "$WP_URL" || exit 1
    # The same URL inside JSON values (WooCommerce's cached block script data), slashes escaped.
    wp search-replace --all-tables --report-changed-only "${SNAPSHOT_URL//\//\\/}" "${WP_URL//\//\\/}" || exit 1
}

# Check if need to install WordPress
if [ ! -f /var/www/html/.post-install-complete ]; then
     wait_for() {
        local retry=60
        local timeout=1
        local start=$(date +%s)

        while [ $(($(date +%s) - $start)) -lt $retry ]; do
            if "$@" > /dev/null 2>&1; then
                return 0
            fi
            sleep $timeout
        done
        return 1
    }

    # Override WP_URL if PUBLIC_URL is set
    if [ -n "$PUBLIC_URL" ]; then
        WP_URL="$PUBLIC_URL"
    fi

    # Wait for database to be ready and then create it.
    DB_PORT=3306
    result=$(wait_for nc -z "${WORDPRESS_DB_HOST}" "${DB_PORT}")
    if [ "$result" == "1" ]; then
        echo "❌ ${WORDPRESS_DB_HOST}:${DB_PORT} is not available"
        touch /var/www/html/.post-install-failed
        exit 1
    fi

    cd '/var/www/html'

    if [ "$1" == "--snapshot" ]; then
        WP_URL="$SNAPSHOT_URL"
        provision_store
        save_snapshot
        exit 0
    fi

    if [ -f "$SNAPSHOT_DIR/inputs" ] && [ "$(cat "$SNAPSHOT_DIR/inputs")" == "$(store_inputs)" ]; then
        echo "Restoring the store from the image's snapshot..."
        restore_store
    else
        echo "The image holds no snapshot of this store: installing it from wordpress.org..."
        provision_store
    fi

    # Last, so it supersedes whatever WP_THEME activated. Its parent, twentytwentyfive,
    # ships with core, and demo-theme itself is bind-mounted from dev/demo-theme/.
    wp theme activate demo-theme

    wp plugin activate alondra
    wp plugin is-active alondra || { echo "❌ alondra failed to activate (missing vendor/ or fatal during bootstrap)"; exit 1; }
    wp plugin activate alondra-helper
    # TODO: Add default settings for Alondra plugin

    wp plugin uninstall $(wp plugin list --status=inactive --field=name | grep -v -v '_\?\(alondra\|learnpress\)' | tr "\n" " ")

    # Bind mounts are the developer's or CI runner's checkouts: chowning them breaks their own
    # file operations (e.g. a release build running beside the stack), so they are skipped.
    prune=()
    while read -r mount; do
        prune+=(-path "$mount" -prune -o)
    done < <(awk '$5 ~ "^/var/www/html/" { print $5 }' /proc/self/mountinfo)
    find /var/www/html "${prune[@]}" -exec chown www-data:www-data {} +
    touch /var/www/html/.post-install-complete
fi
echo "✅ Alondra plugin installed and configured."

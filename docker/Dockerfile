ARG WP_VERSION=6.9.1
ARG PHP_VERSION=8.5
# First boot's defaults, and what the store snapshot below is built for: build-image.sh passes
# the values the stacks are started with.
ARG WP_LOCALE="en_US"
ARG WP_THEME="twentytwentyfour"
ARG WP_PLUGINS="woocommerce"

FROM wordpress:${WP_VERSION}-php${PHP_VERSION} AS base

SHELL ["/bin/bash", "-c"]

# Set UID and GID for www-data to 1000 and fix permissions in www
RUN usermod -u 1000 www-data \
&& groupmod -g 1000 www-data \
&& chown -R www-data:www-data /var/www

# Apache configuration
RUN a2enmod rewrite && echo "ServerName localhost" >> /etc/apache2/apache2.conf

# Above the XDebug layer rather than with the other scripts below, because that layer runs it.
COPY ./toggle-xdebug.sh /usr/local/bin/toggle-xdebug
RUN chmod +x /usr/local/bin/toggle-xdebug

# Setup XDEBUG and PHP configuration.
# opcache.revalidate_freq is 0 rather than the default 2: a host edit would otherwise
# serve stale bytecode for up to two seconds, which reads as an unrelated flake.
# XDebug is installed only where pecl exists and has a release for this PHP: a brand-new PHP
# can precede its XDebug release, and the image is then built without it (toggle-xdebug says so).
# Only pecl's "no release for this PHP" answers skip it; any other failure (network, compile) fails the build.
# "No releases available" is not one of them: pecl prints it as well when the channel is unreachable.
RUN if ! command -v pecl > /dev/null; then \
        echo "pecl is not available: building without XDebug"; \
    elif pecl install xdebug > /tmp/pecl-xdebug.log 2>&1; then \
        cat /tmp/pecl-xdebug.log; \
        docker-php-ext-enable xdebug && toggle-xdebug --mode=off; \
    elif grep -qE 'requires PHP \(version|Failed to download pecl/xdebug within preferred state' /tmp/pecl-xdebug.log; then \
        cat /tmp/pecl-xdebug.log; \
        echo "PECL has no XDebug release for PHP ${PHP_VERSION}: building without it"; \
    else \
        cat /tmp/pecl-xdebug.log; \
        exit 1; \
    fi \
    && rm -f /tmp/pecl-xdebug.log \
    && echo "memory_limit = 256M" > /usr/local/etc/php/conf.d/docker-php-woocommerce.ini \
    && echo "upload_max_filesize = 64M" >> /usr/local/etc/php/conf.d/docker-php-woocommerce.ini \
    && echo "post_max_size = 64M" >> /usr/local/etc/php/conf.d/docker-php-woocommerce.ini \
    && echo "opcache.revalidate_freq = 0" >> /usr/local/etc/php/conf.d/docker-php-woocommerce.ini

# Install required packages
RUN apt-get update && apt-get install -y \
    wget \
    zip \
    mariadb-client \
    subversion \
    netcat-openbsd && \
    apt-get clean && rm -rf /var/lib/apt/lists/*

# Install WP-CLI, pinned: a new major changes what `wp scaffold plugin-tests` writes, which
# setup-tests.sh rewrites. Move both values together (the hash is the release's .phar.sha512).
ARG WP_CLI_VERSION=3.0.1
ARG WP_CLI_SHA512=1483f4d6e463633adf961044b8dee3d231e74a5b44351cc37705ae42d48314262bd8f026218347211fab8b515d270f678d9665b97359de90c050403c70b6b66d
RUN curl -fsSL -o /usr/local/bin/wp "https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar" && \
    echo "${WP_CLI_SHA512}  /usr/local/bin/wp" | sha512sum -c - && \
    chmod +x /usr/local/bin/wp

# WP-CLI 3 runs install and update commands as a faked admin request (its default 'auto' context),
# so admin_init fires: the Freemius SDK redirects there for a minute after an activation, and its
# exit() ends the command with status 0 before it does anything. The system config keeps 2.x's
# 'cli' context; --context=auto still opts a single call in.
RUN mkdir -p /etc/wp-cli && echo 'context: cli' > /etc/wp-cli/config.yml

# A string rewrite, so it needs none of the files copied below.
RUN sed -i 's/exec "$@"/\/usr\/local\/bin\/wp-entrypoint.sh \&\& exec "$@"/g' /usr/local/bin/docker-entrypoint.sh

# Everything below is a copy or a variable, and all of it changes far more often than the
# layers above: keeping it last means editing a provisioning script, a demo image or a store
# setting costs a copy rather than the XDebug compile, the apt install and the WP-CLI download.

# Setup scripts
COPY ./wp-entrypoint.sh /usr/local/bin/wp-entrypoint.sh
COPY ./setup-tests.sh /usr/local/bin/setup-tests.sh
COPY ./run-tests.sh /usr/local/bin/run-tests.sh
RUN chmod +x /usr/local/bin/wp-entrypoint.sh /usr/local/bin/setup-tests.sh /usr/local/bin/run-tests.sh

# Demo store product images and the one file every downloadable product is sold as, baked
# in rather than mounted: changing one means rebuilding and republishing every <wp>-<php> tag.
COPY ./demo-store/images/*.jpg /demo-store/images/
COPY ./demo-store/files/*.pdf /demo-store/files/

# The demo store identity lives here rather than in .env: .env is gitignored and
# already exists on every developer's machine, and compose passes it in as env_file,
# so a value defined there would keep whatever that stale copy holds.
ENV WC_STORE_NAME="Coffee Roasters"
ENV WC_STORE_TAGLINE="Small batch coffee, roasted in Madrid"

ENV WC_STORE_ADDRESS="Calle Melancolía, 1"
ENV WC_STORE_ADDRESS_2="Bajo"
ENV WC_STORE_CITY="Madrid"
ENV WC_STORE_POSTCODE="28001"
ENV WC_DEFAULT_COUNTRY="ES:M"
ENV WC_CURRENCY="EUR"
ENV WC_CURRENCY_POSITION="right_space"
ENV WC_PRICE_THOUSAND_SEPARATOR="."
ENV WC_PRICE_DECIMAL_SEPARATOR=","
ENV WC_WEIGHT_UNIT="kg"
ENV WC_DIMENSION_UNIT="cm"
# Free rather than a flat rate: 007 asserts the cart footer total against product sums
# alone, so a priced shipping line would break six assertions at the next teardown.
ENV WC_SHIPPING_ZONE_METHOD_ID="free_shipping"
ENV WC_SHIPPING_ZONE_METHOD_SETTINGS='{"title":"Free shipping"}'

# The provisioned store, built here once instead of downloaded at every first boot (see
# build-snapshot.sh). A stage of its own, so neither MariaDB's server nor the admin credentials
# reach the image: only the snapshot directory is copied out of it.
FROM base AS snapshot
ARG WP_LOCALE
ARG WP_THEME
ARG WP_PLUGINS
ARG WP_ADMIN_USER
ARG WP_ADMIN_PASSWORD
ARG WP_ADMIN_EMAIL
COPY ./build-snapshot.sh /usr/local/bin/build-snapshot.sh
RUN /usr/local/bin/build-snapshot.sh

FROM base
ARG WP_LOCALE
ARG WP_THEME
ARG WP_PLUGINS
ENV WP_LOCALE="${WP_LOCALE}"
ENV WP_THEME="${WP_THEME}"
ENV WP_PLUGINS="${WP_PLUGINS}"
COPY --from=snapshot /opt/alondra/snapshot /opt/alondra/snapshot

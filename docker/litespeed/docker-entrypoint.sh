#!/bin/bash
# WebP Express docker/litespeed entrypoint wrapper.
#
# The litespeedtech/litespeed base image has no WordPress logic of its own
# (unlike the wordpress:* images used by the other environments), so this
# wrapper generates wp-config.php from the WORDPRESS_DB_* environment on
# first boot - the file then lives in the wordpress_data volume - and
# hands over to the image's own /entrypoint.sh (which downloads a trial
# license key if needed and starts LiteSpeed).
set -e

DOCROOT=/var/www/vhosts/localhost/html
CONFIG_FILE="$DOCROOT/wp-config.php"

php_escape() {
    # Escape a string for use inside a PHP single-quoted string literal.
    printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e "s/'/\\\\'/g"
}

if [ ! -f "$CONFIG_FILE" ]; then
    echo "webp-express/litespeed: generating $CONFIG_FILE"
    mkdir -p "$DOCROOT"

    DB_NAME_ESCAPED=$(php_escape "${WORDPRESS_DB_NAME:-wordpress}")
    DB_USER_ESCAPED=$(php_escape "${WORDPRESS_DB_USER:-wordpress}")
    DB_PASSWORD_ESCAPED=$(php_escape "${WORDPRESS_DB_PASSWORD:-}")
    DB_HOST_ESCAPED=$(php_escape "${WORDPRESS_DB_HOST:-db:3306}")

    if [ "${WORDPRESS_DEBUG:-}" = "1" ] || [ "${WORDPRESS_DEBUG:-}" = "true" ]; then
        WP_DEBUG_VALUE="true"
    else
        WP_DEBUG_VALUE="false"
    fi

    # Fresh salts per installation (the generated file persists in the volume).
    salt() { openssl rand -hex 32; }

    {
        echo '<?php'
        echo "define( 'DB_NAME', '$DB_NAME_ESCAPED' );"
        echo "define( 'DB_USER', '$DB_USER_ESCAPED' );"
        echo "define( 'DB_PASSWORD', '$DB_PASSWORD_ESCAPED' );"
        echo "define( 'DB_HOST', '$DB_HOST_ESCAPED' );"
        echo "define( 'DB_CHARSET', 'utf8' );"
        echo "define( 'DB_COLLATE', '' );"
        echo "define( 'AUTH_KEY',         '$(salt)' );"
        echo "define( 'SECURE_AUTH_KEY',  '$(salt)' );"
        echo "define( 'LOGGED_IN_KEY',    '$(salt)' );"
        echo "define( 'NONCE_KEY',        '$(salt)' );"
        echo "define( 'AUTH_SALT',        '$(salt)' );"
        echo "define( 'SECURE_AUTH_SALT', '$(salt)' );"
        echo "define( 'LOGGED_IN_SALT',   '$(salt)' );"
        echo "define( 'NONCE_SALT',       '$(salt)' );"
        echo "\$table_prefix = 'wp_';"
        echo "define( 'WP_DEBUG', $WP_DEBUG_VALUE );"
        # Environment-provided extras (debug logging etc.), baked in like the
        # wordpress:* images do - the cli service shares this wp-config.php
        # through the volume, so no runtime eval is needed.
        if [ -n "${WORDPRESS_CONFIG_EXTRA:-}" ]; then
            printf '%s\n' "$WORDPRESS_CONFIG_EXTRA"
        fi
        echo "if ( ! defined( 'ABSPATH' ) ) {"
        echo "    define( 'ABSPATH', __DIR__ . '/' );"
        echo "}"
        echo "require_once ABSPATH . 'wp-settings.php';"
    } > "$CONFIG_FILE"

    # PHP under LiteSpeed runs as uid 1000 (ubuntu in the base image).
    chown 1000:1000 "$CONFIG_FILE"
fi

exec /entrypoint.sh "$@"

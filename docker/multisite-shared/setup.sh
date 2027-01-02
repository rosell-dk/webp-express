#!/bin/sh
#
# Multisite scenario setup - installs WordPress, creates the sub-sites,
# activates the plugin and configures it for the scenario.
#
# Run from a scenario folder (docker/multisite-*), after `docker compose up -d`:
#   docker compose run --rm cli sh /var/www/html/wp-content/plugins/webp-express/docker/multisite-shared/setup.sh
#
# Idempotent - safe to re-run (it skips what is already in place).
#
# Scenario parameters come from the scenario compose file (cli service env):
#   MS_TYPE:     subdir | subdomain
#   MS_ACTIVATE: network | persite
#   MS_STRUCTURE: imageroots | docroot

set -e

WE=/var/www/html/wp-content/plugins/webp-express
SHARED=$WE/docker/multisite-shared

echo "== WebP Express multisite scenario setup =="
echo "   type: $MS_TYPE   activation: $MS_ACTIVATE   structure: $MS_STRUCTURE"

# ---- 1. WordPress multisite (skipped when already installed) ----

# The site URL includes the host-mapped port (http://localhost:$MS_PORT), so
# the scenario is browsable directly and nothing redirects to a hostname
# that only resolves inside the docker network.
SITE_URL=http://localhost:$MS_PORT

if wp core is-installed --url=$SITE_URL 2>/dev/null; then
    echo "-- WordPress is already installed"
else
    echo "-- installing WordPress multisite ($MS_TYPE) at $SITE_URL"
    # --url pins the network domain (localhost:PORT) - without it, the network
    # is created with a generic domain that matches nothing.
    if [ "$MS_TYPE" = "subdomain" ]; then
        wp core multisite-install --skip-config --skip-email --subdomains \
            --url=$SITE_URL \
            --title="Multisite Test" --admin_user=admin --admin_password=admin --admin_email=admin@example.test
    else
        wp core multisite-install --skip-config --skip-email \
            --url=$SITE_URL \
            --title="Multisite Test" --admin_user=admin --admin_password=admin --admin_email=admin@example.test
    fi
fi

# ---- 2. Multisite rewrite rules (without them, sub-site URLs 404 before
#        WordPress can route them - a real user pastes these during the
#        network setup) ----

HTACCESS=/var/www/html/.htaccess
if [ -f "$HTACCESS" ] && grep -q "multisite-test-env" "$HTACCESS"; then
    echo "-- root .htaccess multisite rules already in place"
else
    echo "-- writing root .htaccess multisite rewrite rules ($MS_TYPE)"
    cat > "$HTACCESS" <<'EOF'
# BEGIN multisite-test-env (docker scenario rules)
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
RewriteBase /
RewriteRule ^index\.php$ - [L]
__REWRITE_RULES__
</IfModule>
# END multisite-test-env
EOF
    if [ "$MS_TYPE" = "subdomain" ]; then
        sed -i "s|__REWRITE_RULES__|# add a trailing slash to /wp-admin\nRewriteRule ^wp-admin$ wp-admin/ [R=301,L]\n\nRewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\nRewriteRule ^(wp-(content\|admin\|includes).*) \$1 [L]\nRewriteRule ^(.*\\.php)\$ \$1 [L]\nRewriteRule . index.php [L]|" "$HTACCESS"
    else
        sed -i "s|__REWRITE_RULES__|# add a trailing slash to /wp-admin\nRewriteRule ^([_0-9a-zA-Z-]+/)?wp-admin$ \$1wp-admin/ [R=301,L]\n\nRewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\nRewriteRule ^([_0-9a-zA-Z-]+/)?(wp-(content\|admin\|includes).*) \$2 [L]\nRewriteRule ^([_0-9a-zA-Z-]+/)?(.*\\.php)\$ \$2 [L]\nRewriteRule . index.php [L]|" "$HTACCESS"
    fi
fi

# ---- 3. Sub-sites (skipped when already created) ----

for slug in site2 site3; do
    if wp site list --fields=domain,path --format=csv --url=$SITE_URL 2>/dev/null | grep -q "$slug"; then
        echo "-- /$slug already exists"
    else
        echo "-- creating /$slug"
        if [ "$MS_TYPE" = "subdomain" ]; then
            # sub-sites become <slug>.localhost:<port> (browsers resolve
            # *.localhost to the loopback address, so they are browsable too)
            wp site create --slug=$slug --title="Site $slug" --url=$SITE_URL
        else
            wp site create --slug=$slug --title="Site $slug" --url=$SITE_URL
        fi
    fi
done

# ---- 3. Plugin activation ----

if [ "$MS_ACTIVATE" = "network" ]; then
    if wp plugin is-active webp-express --network --url=$SITE_URL; then
        echo "-- plugin already network-activated"
    else
        wp plugin activate webp-express --network --url=$SITE_URL
    fi
else
    # per-site activation: activate within each site (main + the two sub-sites).
    # --url selects the site; the hosts resolve through the compose network aliases.
    MAIN_URL=$SITE_URL
    if [ "$MS_TYPE" = "subdomain" ]; then
        # sub-sites live at <slug>.localhost:<port> (browsers resolve *.localhost
        # to the loopback address, so they are browsable too)
        SITE2_URL=http://site2.localhost:$MS_PORT
        SITE3_URL=http://site3.localhost:$MS_PORT
    else
        SITE2_URL=$SITE_URL/site2
        SITE3_URL=$SITE_URL/site3
    fi
    for url in $MAIN_URL $SITE2_URL $SITE3_URL; do
        if wp plugin is-active webp-express --url=$url; then
            echo "-- plugin already active on $url"
        else
            wp plugin activate webp-express --url=$url
        fi
    done
fi

# ---- 4. Plugin settings + test images ----

echo "-- configuring WebP Express (settings, rules, test images)"
wp eval-file $SHARED/configure.php

echo ""
echo "Setup complete. Browsable at $SITE_URL (sub-sites:"
if [ "$MS_TYPE" = "subdomain" ]; then
    echo "                 site2.localhost:$MS_PORT, site3.localhost:$MS_PORT)"
else
    echo "                 $SITE_URL/site2, $SITE_URL/site3 - wp-admin at"
    echo "                 $SITE_URL/site2/wp-admin/ etc.)"
fi
echo "Verify the scenario:"
echo "  docker compose run --rm cli wp eval-file $SHARED/verify.php"

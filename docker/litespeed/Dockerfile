FROM litespeedtech/litespeed:6.3.7-lsphp83

# WordPress core into the default vhost's docroot. The image's "docker"
# template vhost serves *:80 for any Host header, with .htaccess processing
# enabled (allowOverride 31) and index.php in its index list - verified by
# probing the base image. PHP runs as uid 1000 (ubuntu).
RUN curl -fsSL https://wordpress.org/latest.tar.gz -o /tmp/wordpress.tar.gz \
    && mkdir -p /var/www/vhosts/localhost/html \
    && tar -xzf /tmp/wordpress.tar.gz -C /var/www/vhosts/localhost/html --strip-components=1 \
    && rm /tmp/wordpress.tar.gz \
    && chown -R 1000:1000 /var/www/vhosts/localhost/html

COPY docker-entrypoint.sh /docker-entrypoint.sh
RUN chmod +x /docker-entrypoint.sh

ENTRYPOINT ["/docker-entrypoint.sh"]
CMD []

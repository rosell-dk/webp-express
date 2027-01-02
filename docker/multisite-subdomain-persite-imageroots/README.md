# multisite-subdomain-persite-imageroots

Multisite test scenario: **subdomain** install, plugin **per-site-activated**, destination structure **imageroots** (#612).

- URL: http://localhost:8096 (sub-sites: see docker/README.md)

`powershell
Copy-Item .env.example .env    # first time only
docker compose up -d
docker compose run --rm cli sh /var/www/html/wp-content/plugins/webp-express/docker/multisite-shared/setup.sh
docker compose run --rm cli wp eval-file /var/www/html/wp-content/plugins/webp-express/docker/multisite-shared/verify.php
``

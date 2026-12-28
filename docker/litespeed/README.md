# litespeed

See [../README.md](../README.md) for the shared instructions.

- URL: http://localhost:8083
- **LiteSpeed Web Server 6.3.7** (Enterprise, trial key) with LiteSpeed
  PHP 8.3 (`litespeedtech/litespeed:6.3.7-lsphp83`) - the server most
  shared hosts run, whose `.htaccess` handling the move-resilient-rules
  investigation (phase 6 of the path plan) is tested against.
- The repository is bind-mounted into `wp-content/plugins/webp-express`.
- The docroot is `/var/www/vhosts/localhost/html` (the image's "docker"
  template vhost serves `:80` for any Host header, with `.htaccess`
  enabled). PHP runs as uid 1000 (`ubuntu`); the cli service matches it.
- First boot downloads a LiteSpeed trial key (needs internet) and the
  entrypoint generates `wp-config.php` from the environment - WordPress
  is baked into the image, there is no `wordpress:*` entrypoint magic.
- Database shell: `docker compose exec db mariadb -u wordpress -p`
  (password in `.env`).
- WP-CLI: `docker compose run --rm cli wp ...`.

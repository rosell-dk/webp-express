# Apache PHP 8.3 - development

See [../README.md](../README.md) for the shared instructions.

- URL: http://localhost:8080
- The repository is bind-mounted into `wp-content/plugins/webp-express`.
- Apache modules are enabled in `Dockerfile`. Rebuild with
  `docker compose up -d --build` and check with
  `docker compose exec wordpress apache2ctl -M`.
- Database shell: `docker compose exec db mariadb -u wordpress -p`
  (password in `.env`).
- WP-CLI: `docker compose run --rm cli wp ...`.

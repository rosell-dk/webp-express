# Apache PHP 8.3 - prerelease

See [../README.md](../README.md) for the shared instructions.

- URL: http://localhost:8081
- No plugin mount: install the release zip through wp-admin or WP-CLI,
  exactly like a real user.
- Debug log: `docker compose exec wordpress cat wp-content/debug.log`.
- Reinstall from scratch: `docker compose down -v` then `docker compose up -d`.
- WP-CLI: `docker compose run --rm cli wp ...`.

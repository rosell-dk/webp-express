# nginx + PHP-FPM 8.3 - development

See [../README.md](../README.md) for the shared instructions.

- URL: http://localhost:8082
- The repository is bind-mounted into `wp-content/plugins/webp-express`.
- The nginx configuration (with WebP Express rewrite rules) is `nginx.conf`.
- WordPress is only reached through nginx; PHP-FPM has no published port.
- WP-CLI: `docker compose run --rm cli wp ...`.

## Testing with curl

Request an uploaded image (expect webp when `Accept` includes it):

```powershell
curl.exe -sI -H "Accept: image/webp,*/*" http://localhost:8082/wp-content/uploads/2026/12/DM-204x300.jpg
```

Request webp-on-demand directly:

```powershell
curl.exe -sI -H "Accept: image/webp,*/*" "http://localhost:8082/wp-content/plugins/webp-express/wod/webp-on-demand.php?xsource=x/var/www/html/wp-content/uploads/2026/12/DM-204x300.jpg&wp-content=wp-content&hash=hellokitty"
```

Outside image roots (should not be allowed):

```powershell
curl.exe -sI -H "Accept: image/webp,*/*" "http://localhost:8082/wp-content/plugins/webp-express/wod/webp-on-demand.php?xsource=x/var/www/outside/secret.jpg&wp-content=wp-content&hash=hellokitty"
```

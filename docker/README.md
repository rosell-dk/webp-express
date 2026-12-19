# Docker test environments

Development-only. These environments are **not** part of the plugin and are
excluded from the release artifact (`scripts/sync-to-svn.ps1` skips this
folder).

They give you a real WordPress to develop and test against, without touching
your machine's PHP, Apache or MySQL setup.

| Folder | Stack | URL | Purpose |
| --- | --- | --- | --- |
| `apache-php83-dev` | Apache + PHP 8.3 | http://localhost:8080 | Everyday development. The plugin checkout is bind-mounted into WordPress. |
| `apache-php83-prerelease` | Apache + PHP 8.3 | http://localhost:8081 | Final check before a release. Nothing is mounted: install the plugin as a zip, like a real user. |
| `nginx-fpm-php8.3-dev` | nginx + PHP-FPM 8.3 | http://localhost:8082 | Development on nginx, including the nginx rewrite rules. |

The dev environments mount this repository into
`wp-content/plugins/webp-express`, so edits are live immediately (just reload
the page). The prerelease environment has no mount on purpose - it tests what
users actually download.

## Requirements

Docker Desktop (with Docker Compose v2). Nothing else - no local PHP,
WordPress or database is needed.

## Starting an environment

```powershell
cd docker\apache-php83-dev
Copy-Item .env.example .env    # first time only
docker compose up -d
```

Then open the URL from the table and complete the WordPress install (only the
first time). The site and database live in Docker volumes, so they survive
`docker compose stop` and `down`.

Useful commands (run in the environment's folder):

```powershell
docker compose ps                 # container status
docker compose logs -f            # follow logs
docker compose stop               # stop, keep containers and data
docker compose start              # start again
docker compose down               # remove containers and network
docker compose down -v            # also delete the WordPress install and database
```

`down -v` is destructive: it deletes your WordPress installation and its
database.

## WP-CLI

Each compose file has a `cli` service (the official `wordpress:cli-php8.3`
image) that shares the same WordPress installation and plugin checkout. It is
behind a profile, so it does not start with `docker compose up`:

```powershell
docker compose run --rm cli wp --info
docker compose run --rm cli wp plugin list
docker compose run --rm cli wp webp-express convert --help
docker compose run --rm cli wp webp-express convert uploads
docker compose run --rm cli wp webp-express flushwebp
```

The cli service is built from `cli/Dockerfile` (the official CLI image plus
the `imagemagick` package): its bundled `imagick` extension ships without the
JPEG delegate, which would silently disable JPEG quality detection - and with
it "auto quality" and `auto-limit-headroom`.

In the prerelease environment, WP-CLI is handy for installing the zip:

```powershell
docker compose cp ..\..\webp-express.zip wordpress:/tmp/webp-express.zip
docker compose run --rm cli wp plugin install /tmp/webp-express.zip --force
```

## Credentials

`DB_PASSWORD` and `DB_ROOT_PASSWORD` live in each environment's `.env`, which
is gitignored. `.env.example` has placeholder values. The values must match the
existing Docker volumes: once the database is initialized, changing them breaks
the connection (fix: `docker compose down -v`, or edit the database).

The WordPress admin account is created in the browser on first install - pick
your own. It is not stored in this repository.

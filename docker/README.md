# Docker test environments

Development-only. These environments are **not** part of the plugin and are
excluded from the release artifact (`scripts/sync-to-svn.ps1` skips this
folder).

Each environment is named after the **single aspect** it focuses on. They
give you a real WordPress to develop and test against, without touching
your machine's PHP, Apache or MySQL setup.

| Folder | Aspect | URL |
| --- | --- | --- |
| `apache` | Everyday development (Apache + PHP 8.3). The plugin checkout is bind-mounted into WordPress. | http://localhost:8080 |
| `release-test` | Final check before a release (Apache + PHP 8.3). Nothing is mounted: install the plugin as a zip, like a real user. | http://localhost:8081 |
| `nginx` | Development on nginx, including the nginx rewrite rules. | http://localhost:8082 |
| `litespeed` | LiteSpeed Web Server 6.3.7 + LiteSpeed PHP 8.3 - the `.htaccess`/rewrite behaviour of the server most shared hosts run (phase 6 testing). | http://localhost:8083 |
| `multisite-*` (8) | The full multisite scenario matrix, see below. | http://localhost:8090-8097 |

(`php56` is planned as another base environment.)

The folders were renamed from the longer earlier names (`apache-php83-dev`,
`apache-php83-prerelease`, `nginx-fpm-php8.3-dev`) - each keeps its compose
project name, so existing installations and their volumes carry over.
`dev` was later renamed to `apache` when the `litespeed` environment was
added; it likewise keeps its compose project name (`wordpress-apache`).

## Requirements

Docker Desktop (with Docker Compose v2). Nothing else - no local PHP,
WordPress or database is needed.

## Starting an environment

```powershell
cd docker\apache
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
the `imagemagick` package): its bundled `imagick` extension ships without
the JPEG delegate, which would silently disable JPEG quality detection - and
with it "auto quality" and `auto-limit-headroom`.

In the prerelease environment, WP-CLI is handy for installing the zip:

```powershell
docker compose cp ..\..\webp-express.zip wordpress:/tmp/webp-express.zip
docker compose run --rm cli wp plugin install /tmp/webp-express.zip --force
```

## The multisite scenario matrix

The eight `multisite-*` environments cover the full matrix that the
multisite destination analysis (#612) found relevant - note that the
**activation mode** matters more for the path bugs than the subdirectory /
subdomain difference (the uploads layout `sites/<id>` is identical in both;
the difference is only URL/domain handling):

| Folder | Install | Activation | Destination structure | Port |
| --- | --- | --- | --- | --- |
| `multisite-subdir-network-imageroots` | subdirectory | network | image-roots | 8090 |
| `multisite-subdir-network-docroot` | subdirectory | network | doc-root | 8091 |
| `multisite-subdir-persite-imageroots` | subdirectory | per-site | image-roots | 8092 |
| `multisite-subdir-persite-docroot` | subdirectory | per-site | doc-root | 8093 |
| `multisite-subdomain-network-imageroots` | subdomain | network | image-roots | 8094 |
| `multisite-subdomain-network-docroot` | subdomain | network | doc-root | 8095 |
| `multisite-subdomain-persite-imageroots` | subdomain | per-site | image-roots | 8096 |
| `multisite-subdomain-persite-docroot` | subdomain | per-site | doc-root | 8097 |

All eight share their build and their scripts through `multisite-shared/`.
The site URL of a scenario is `http://localhost:<port>` - the host-mapped
port is part of the site URL, so browsing works directly and nothing
redirects to a hostname that only resolves inside the docker network:

- subdirectory scenarios: `http://localhost:<port>`, sub-sites at
  `/site2`, `/site3`
- subdomain scenarios: `http://localhost:<port>` (main site), sub-sites at
  `http://site2.localhost:<port>` - browsers resolve `*.localhost` to the
  loopback address, so no hosts-file entries are needed

### Setting up a scenario

```powershell
cd docker\multisite-subdir-network-imageroots
Copy-Item .env.example .env    # first time only
docker compose up -d
# wait a moment for the first boot (wp-config generation), then:
docker compose run --rm cli sh /var/www/html/wp-content/plugins/webp-express/docker/multisite-shared/setup.sh
```

The setup is idempotent: it installs WordPress multisite, creates the
sub-sites (site2, site3), activates the plugin (network-wide or per-site,
as the scenario dictates), saves the plugin settings through the plugin's
own save path (`RuntimeConfigGenerator::saveConfigurationAndHTAccess` with forced rules -
exactly like a real settings save, in the right blog context), places test
images (the same-named file in every site - the collision probe) and
converts them in each site's own context, like the upload hook does.

Two docker gotchas are handled by the scripts (they cost real debugging
time, so they are documented here for the future):

- the modern WordPress image **evals** `WORDPRESS_CONFIG_EXTRA` at runtime
  instead of baking it into wp-config.php, so the cli service needs the same
  multisite constants as the web container - otherwise `is_multisite()` is
  false in the CLI context and every multisite WP-CLI command fails;
- creating the plugin's content/cache dirs before the first save used to
  be required (the `.htaccess` writer did not create missing directories,
  and the cache-dir rules were silently dropped otherwise); since #664
  `HTAccess::saveRules()` creates missing target dirs itself, so the
  configure step's pre-creation is now just belt-and-braces (the content
  dir is still needed first, as the config dir creation is not recursive).

Admin: `admin` / `admin` (created by setup.sh, not stored in this repository).

### Verifying a scenario (automated test)

```powershell
docker compose run --rm cli wp eval-file /var/www/html/wp-content/plugins/webp-express/docker/multisite-shared/verify.php
```

The script asserts the **desired** conventions from the #612 analysis
against hardcoded expectations (an oracle independent of the plugin's own
path calculations): converted sub-site images land at `sites/<id>` paths,
the deletion hook removes the delivered webp, requests are served directly
by the rules, and same-named uploads of two sub-sites stay distinct. It
exits non-zero on failure, so it is automatable: before the phase 4 fix the
image-roots scenarios fail it (reproducing the four consequence cases) and
the doc-root scenarios pass (validating the immunity analysis) - after the
fix, all eight pass.

### How these scenarios are meant to be automated

The preferred way to test plugin behaviour that depends on a **real web
server and real rewrites** (`.htaccess` rules, `REQUEST_FILENAME`, direct
delivery vs PHP fallback) is exactly this shape: a deterministic docker
environment plus a script that asserts filesystem state and real HTTP
responses, exiting non-zero on failure. The PHPUnit suite (and the standard
WordPress unit-test setup) run in a CLI process without a web server, so
they cannot cover the delivery layer at all - which is where the path bugs
live. The two layers complement each other:

- PHPUnit (`composer test`): pure logic, path calculations, config - fast,
  runs everywhere.
- docker scenarios + verify scripts: activation modes, multisite, delivery,
  headers, rules - slower, needs Docker.

Because each scenario is `docker compose up` + one command, wiring them
into CI later is trivial (a GitHub Actions workflow running compose + the
verify script per scenario). There is no CI yet (#673 / docs/future.md).

## Credentials

`DB_PASSWORD` and `DB_ROOT_PASSWORD` live in each environment's `.env`, which
is gitignored. `.env.example` has placeholder values. The values must match
the existing Docker volumes: once the database is initialized, changing them
breaks the connection (fix: `docker compose down -v`, or edit the database).

The WordPress admin account is created in the browser on first install - pick
your own. It is not stored in this repository. (In the multisite scenarios,
setup.sh creates `admin` / `admin`.)

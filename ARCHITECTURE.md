# ip2country architecture

A single Docker image that answers "which country is this IP in?" from a local SQLite database built from six free IP-to-country sources. How to run it and its settings: [README.md](README.md).

## Container

One container (`somik123/ip2country`, Ubuntu 26.04) runs nginx and PHP 8.5-FPM on port 80. The database lives in a volume at `/var/www/html/db/`.

```
client ──HTTP──> nginx :80 ──> PHP-FPM ──> index.php ──> db/ip2country.sqlite
                                                     └──> db/ipv4/*.csv, db/ipv6/*.csv (v1 lookups, rebuilds)
```

## Files

| File | What it does |
| --- | --- |
| `Dockerfile` | Installs nginx, PHP and SQLite; writes the nginx site (rewrites `/api/<mode>/<ip>` to `index.php?mode=&ip=`, returns `404` for `/db/`) and the PHP settings. |
| `start.sh` | Container start-up: writes `UPDATE_TOKEN` to `/run/ip2country/update_token` (outside the web root), writes the nginx real-IP config from `TRUSTED_PROXIES`, starts PHP-FPM and nginx, runs `index.php setup`, then checks every 6 h and runs `index.php update` once the database is a week old. |
| `index.php` | Everything else: class `ip2country` (download, build, lookup), the CLI (`setup`, `update`), the API and the HTML search page. |
| `ico/`, `favicon.ico` | Icons for the search page. |
| `docker-compose.yml` | Example deployment: port 8080, volume `ip2country_db`. |
| `tests/smoke.sh` | Starts an image, waits for the real data to download, and checks the API over HTTP. |
| `.github/workflows/main.yaml` | CI, see below. |

## API (`index.php`)

| Endpoint | What it does |
| --- | --- |
| `/api/v2/<ip>` | Lookup from the SQLite database. `503` while the database isn't built yet. |
| `/api/b64/<base64 ip>` | Same as v2, with the IP base64-encoded. |
| `/api/v1/<ip>` | Lookup straight from the CSV files (slow; at most 2 at once, else `429`). |
| `/api/ip` | The caller's IP (from `X-Forwarded-For` only if the proxy is trusted). |
| `/api/setup`, `/api/update` | Build or rebuild the database; need `X-Update-Token` to match `UPDATE_TOKEN` (empty = disabled). `409` if an update is running. |

Lookups return `country` (majority vote), `confidence` and `raw_country` (one answer per source). Private and loopback addresses return `Local`.

## Database build and update

1. Download each source (IP2Location LITE DB1 zips and five `sapics/ip-location-db` CSVs, for IPv4 and IPv6) into `db/tmp/`. A source that fails or has fewer than 1000 rows keeps its previous CSV.
2. Build a new SQLite file in `db/tmp/` with one table per source (`ipv4_<n>`, `ipv6_<n>`); at least 3 usable sources per IP version are required, else the old database is kept.
3. Rename it over `db/ip2country.sqlite`. `PRAGMA user_version` holds `SCHEMA_VERSION`; a mismatch makes `setup` rebuild.

A lock file (`db/update.lock`) stops two updates running at once.

## CI and images

`.github/workflows/main.yaml` runs on every push:

1. Builds the image for amd64 and runs `tests/smoke.sh` against it.
2. On `main` only: sets up QEMU and Buildx, logs in to Docker Hub (secrets `DOCKERHUB_USERNAME`, `DOCKERHUB_TOKEN`), then builds `linux/amd64,linux/arm64` and pushes `somik123/ip2country:latest` (GitHub Actions cache). The arm64 image is not smoke-tested.

# IP-to-Country

This script will download IP to Country CSV files from multiple location and convert it to SQLite3 database for easy access.

Retreve country by providing the IP in the format: https://example.com/api/v2/1.1.1.1

The Docker image `somik123/ip2country` is built for `linux/amd64` and `linux/arm64`.

## Updating the database

The database is created when the container starts for the first time. After that, the container updates it automatically once it is a week old.

To update it right away:

```
docker exec -u www-data ip2country php /var/www/html/index.php update
```

To update over HTTP, set `UPDATE_TOKEN` to a long random value and send it in a header:

```
wget -qO- --header="X-Update-Token: your-token" https://example.com/api/update
```

The old database stays in use until the new one is complete. If a source cannot be downloaded, its previous copy is used.

## Settings

Set these as environment variables, or in a `.env` file next to `docker-compose.yml`.

| Variable | Description |
|---|---|
| `UPDATE_TOKEN` | Secret needed for `/api/update` and the "Update Database" link. If it is empty, updates over HTTP are disabled. |
| `TRUSTED_PROXIES` | Comma separated IPs or ranges of your reverse proxies, e.g. `172.18.0.1`. `/api/ip` only uses the `X-Forwarded-For` header if it comes from one of these. If it is empty, all proxies are trusted, so visitors can fake the IP that is shown for them. |
| `LOG_LOOKUPS` | `true` (default) logs one line per lookup: who asked, which IP and the answer. `false` turns it off. |

## Logs

Everything goes to the container console: `docker logs -f ip2country`. That covers the start-up and update messages (with date and time), the nginx access and error logs, PHP errors, and the lookups, for example:

```
2026-12-18 14:08:23 lookup client=172.18.0.3 ip=8.8.8.8 api=v2 country=US confidence=100% sources=US,US,US,US,US,US
2026-12-18 14:07:26 lookup client=172.18.0.3 ip=1.1.1.1 api=v2 refused=503
```

`refused` gives the HTTP status of a lookup that was not answered: `400` not a valid IP, `429` too many CSV lookups, `503` database not built yet.

## How to use (with docker-compose)
1. Copy the `docker-compose.yml` to a folder of your choice.
1. Edit the file and change the container name.
1. Start the container with the following command:
   ```
   docker compose up -d
   ```

## How to use (with docker command)
Pull docker image: 
```
docker image pull somik123/ip2country:latest
```

Create a volume for the database files:
```
docker volume create ip2country_db
```

Start the container with the command:
```
docker run -d -p 8080:80 -e UPDATE_TOKEN=your-token -v ip2country_db:/var/www/html/db --name ip2country somik123/ip2country:latest
```

> **Note:** that this will run the container with port `8080` on host mapped to the container's nginx running on port `80`.

> **Note:** Older versions of this page mounted the volume on `/var/www/html`, which keeps running the old code after an upgrade. If you used that command, create the container again with a new volume and the command above.

## Data sources

- [IP2Location LITE](https://lite.ip2location.com)
- [ip-location-db](https://github.com/sapics/ip-location-db), which includes data from [DB-IP](https://db-ip.com) and [MaxMind GeoLite2](https://www.maxmind.com). See its page for the license of each database.

## Testing

```
docker build -t ip2country:test .
bash tests/smoke.sh ip2country:test
```

> Updated: 2026-12-12
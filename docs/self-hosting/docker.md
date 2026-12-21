---
description: Run Pricore in production with Docker Compose behind a reverse proxy.
---

# Docker

The official image `ghcr.io/pricorephp/pricore` contains PHP, FrankenPHP and the built frontend. The compose file runs it as five containers:

| Service | Runs | Port |
|---------|------|------|
| `app` | The web interface and Composer API | 8000 |
| `horizon` | Background jobs | - |
| `scheduler` | Scheduled tasks | - |
| `reverb` | WebSockets for live updates | 8080 |
| `redis` | Queue, cache and sessions | - |

Data is kept in three volumes: `pricore-database` for the SQLite database, `pricore-storage` for archives, logs and generated keys, and `redis-data`.

## Installing

```bash
curl -o docker-compose.yml https://raw.githubusercontent.com/pricorephp/pricore/main/docker-compose.yml
```

Create a `.env` next to it. Docker Compose reads it automatically:

```bash
APP_URL=https://pricore.example.com
APP_KEY=base64:...

# Your reverse proxy, as the container sees it
TRUSTED_PROXIES=172.16.0.0/12

# Any random values, shared by Pricore and Reverb
REVERB_APP_KEY=...
REVERB_APP_SECRET=...
```

Generate the values with:

```bash
echo "APP_KEY=base64:$(openssl rand -base64 32)"
echo "REVERB_APP_KEY=$(openssl rand -hex 16)"
echo "REVERB_APP_SECRET=$(openssl rand -hex 32)"
```

::: warning Set your own Reverb credentials
Without them, the compose file uses defaults that are public in the Pricore repository. Anyone who can reach Reverb could then listen in on updates, such as sync activity and package names.
:::

Without an `APP_KEY`, the container generates one on first boot and stores it in `storage/app_key` on the volume. That works, but a key you manage yourself is easier to back up and harder to lose.

Start Pricore and create the first account:

```bash
docker compose up -d
docker compose exec app php artisan pricore:install
```

On every start, the `app` container runs the migrations and caches the configuration. On the first start it also creates the SQLite database and the OAuth keys for the [MCP server](/guide/mcp). The other containers wait until `app` is healthy.

## Configuration

The compose file passes only a few variables from `.env` to the containers. Mail, GitHub OAuth and most other settings are ignored until you pass them too. The easiest way is a `docker-compose.override.yml` next to the compose file, which gives the containers everything in `.env`:

```yaml
x-pricore: &pricore
  env_file: .env

services:
  app: *pricore
  horizon: *pricore
  scheduler: *pricore
```

Docker Compose merges it automatically, and it stays yours when you download a newer `docker-compose.yml`. Run `docker compose up -d` after every change to `.env`. See [Configuration](/getting-started/configuration) for all variables.

To use MySQL or PostgreSQL instead of SQLite, set `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` in `.env`, with the override file above. `APP_PORT` changes the port the web interface is published on.

## Reverse proxy

Run Pricore behind a proxy that terminates TLS. The proxy must forward `/app` to the Reverb container for live updates to work.

Set `TRUSTED_PROXIES` to the address the container sees, so Pricore knows the real client IP. For a proxy on the same machine that is the gateway of the Docker network, not `127.0.0.1`; `172.16.0.0/12` covers Docker's usual range. Make sure port 8000 and 8080 can only be reached through the proxy, for example with a firewall.

::: code-group

```caddyfile [Caddy]
pricore.example.com {
    reverse_proxy /app* localhost:8080
    reverse_proxy localhost:8000
}
```

```nginx [nginx]
server {
    listen 443 ssl;
    http2 on;
    server_name pricore.example.com;

    ssl_certificate     /etc/ssl/pricore.pem;
    ssl_certificate_key /etc/ssl/pricore.key;

    # At least ARTIFACT_MAX_SIZE, for package uploads
    client_max_body_size 64M;

    location / {
        proxy_pass http://localhost:8000;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    location /app {
        proxy_pass http://localhost:8080;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
    }
}
```

:::

### Without a proxy {#without-a-proxy}

On your own machine, the browser connects to Reverb directly. Add this to `.env`, or live updates won't work:

```bash
REVERB_ECHO_PORT=8080
REVERB_ECHO_SCHEME=http
```

## Updating

```bash
docker compose pull
docker compose up -d
```

Read [Updating](/self-hosting/updating) first: it covers backups, pinning a version and going back.

## Common tasks

```bash
# Follow the logs of all containers
docker compose logs -f

# Run an artisan command
docker compose exec app php artisan sync:repository --all
```

See [Commands](/reference/commands) for all artisan commands, [Backups](/self-hosting/backups) for backing up the volumes and [Troubleshooting](/troubleshooting) when something doesn't work.

---
description: Update Pricore with Docker or from source, pin a version, and go back when something goes wrong.
---

# Updating

Before every update:

1. Read the [release notes](https://github.com/pricorephp/pricore/releases) of the versions in between.
2. [Make a backup](/self-hosting/backups). Migrations change the database, and that is your way back.

## Docker

```bash
docker compose pull
docker compose up -d
```

The new `app` container runs the migrations when it starts. The other containers wait until it's healthy.

New versions sometimes add settings to `docker-compose.yml`. Keep your own changes in `docker-compose.override.yml`, as described in [Configuration](/self-hosting/docker#configuration), and you can download the current file without losing them:

```bash
curl -o docker-compose.yml https://raw.githubusercontent.com/pricorephp/pricore/main/docker-compose.yml
```

### Pinning a version

The `latest` tag moves with every release. To decide yourself when to update, set the image in `docker-compose.override.yml`. You can pin an exact version, such as `v0.63.0`:

```yaml
x-pricore: &pricore
  image: ghcr.io/pricorephp/pricore:v0.63.0
  env_file: .env

services:
  app: *pricore
  horizon: *pricore
  scheduler: *pricore
  reverb:
    image: ghcr.io/pricorephp/pricore:v0.63.0
```

All four services must run the same version.

## From source

Run these as the user that owns the files:

```bash
php artisan down
git fetch --tags
git checkout v0.63.0
composer install --no-dev --optimize-autoloader
php artisan route:clear
npm ci
npm run build
php artisan migrate --force
php artisan optimize
php artisan horizon:terminate
php artisan reverb:restart
php artisan up
```

systemd starts Horizon and Reverb again with the new code. Reload PHP-FPM as well if you turned off OPcache's timestamp checks.

## Going back

An older version may not understand a database that a newer one has migrated. To go back, stop Pricore, [restore the backup](/self-hosting/backups#restoring) you made before the update, and start the old version.

## Older Docker volume layout

Older compose files mounted `pricore-database` on `/app/database`. That hid the migrations shipped with each new image, so upgrades skipped them. The container now refuses to start with that layout.

Download the current `docker-compose.yml`, or change the `pricore-database` mounts in your own file to `/app/database/data`. The database moves along with the volume. If you set `DB_DATABASE` yourself, change it to `/app/database/data/database.sqlite`. The old `migrations`, `factories` and `seeders` directories left on the volume can be deleted; keep the `database.sqlite` file.

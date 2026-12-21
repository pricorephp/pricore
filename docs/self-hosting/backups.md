---
description: What to back up on a Pricore server, how to do it, and how to restore it.
---

# Backups

Back up these, together:

- **The database.** All organizations, packages, versions and tokens.
- **Package archives.** `storage/app/private` on the local disk, or your S3 bucket. A sync doesn't rebuild missing archives, and archives of older branch commits are still needed by existing lock files. Uploaded packages exist nowhere else.
- **`APP_KEY`.** Without it, SSH keys and Git credentials can't be decrypted. In Docker without your own key, it is in `storage/app_key`.
- **The OAuth keys** `storage/oauth-private.key` and `storage/oauth-public.key`, if you use the [MCP server](/guide/mcp). Without them, connected AI clients have to sign in again.

Redis only holds the queue, cache and sessions, and doesn't need a backup.

## Making a backup

### Docker with SQLite

```bash
# The database, as a consistent copy
docker compose exec app php -r "@unlink('/app/database/data/backup.sqlite'); (new PDO('sqlite:/app/database/data/database.sqlite'))->exec(\"VACUUM INTO '/app/database/data/backup.sqlite'\");"
docker compose cp app:/app/database/data/backup.sqlite ./database.sqlite

# Archives, the generated APP_KEY and the OAuth keys
docker compose cp app:/app/storage ./storage
```

Also keep a copy of your `.env` and `docker-compose.override.yml`.

### Other databases

::: code-group

```bash [SQLite]
sqlite3 /path/to/database.sqlite ".backup database.sqlite"
```

```bash [MySQL]
mysqldump -u pricore -p pricore > pricore.sql
```

```bash [PostgreSQL]
pg_dump -U pricore pricore > pricore.sql
```

:::

Copy the `storage` directory along with it, unless your archives are on S3.

## Restoring

Use the same Pricore version the backup was made with, then [update](/self-hosting/updating).

### Docker with SQLite {#restoring-docker}

On a new server, put `docker-compose.yml`, `.env` and `docker-compose.override.yml` in place first. This replaces the current data:

```bash
docker compose up --no-start
docker compose stop
docker compose cp ./storage/. app:/app/storage
docker compose cp ./database.sqlite app:/app/database/data/database.sqlite
docker compose up -d
```

### Other databases {#restoring-other}

Stop the web server, Horizon and the scheduler. Restore the database dump into an empty database, put `storage` back and make it writable for the web server user. Set the original `APP_KEY` and start everything again.

### Check the result

1. Sign in and open a repository. **Sync Now** fails if `APP_KEY` is wrong, because the credentials can't be decrypted.
2. Install a package in a project with a cleared Composer cache: `composer clear-cache && composer install`. This checks the archives and a token.

Try a restore once before you need it.

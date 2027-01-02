---
description: Solutions for syncs that fail, missing versions, Composer errors, live updates and Docker problems.
---

# Troubleshooting

Start with the status: a repository's **Sync History** shows why a sync failed, and Horizon at `/horizon` shows failed background jobs.

## Composer

### Composer asks for credentials or answers 401 {#composer-401}

The token is missing, wrong, expired or for another organization. [Access tokens](/guide/tokens#troubleshooting) lists what to check.

### Could not find a matching version

1. Open the package in Pricore and check that the version is listed. If not, see [A version is missing](#a-version-is-missing).
2. Check that the repository URL in `composer.json` ends with the slug of the right organization.
3. A `dev-` version needs a matching `minimum-stability`, or an explicit `dev-main` in `require`.
4. Composer caches metadata. Run `composer clear-cache` and try again.

### Installing an old lock file answers 404 {#lock-file-404}

The archive of that commit was removed by `dist:cleanup` and could not be [built again](/guide/dist-mirroring#rebuilding-removed-archives). Run `composer update` for the package, or raise the [retention period](/guide/dist-mirroring#cleaning-up).

## Syncing

### Nothing syncs

The queue worker isn't running, or can't reach Redis.

::: code-group

```bash [Docker]
docker compose ps
docker compose logs horizon
```

```bash [Without Docker]
php artisan horizon:status
journalctl -u pricore-horizon
```

:::

### Pushes don't start a sync

Your Git provider must reach Pricore at `APP_URL`. See [Pushes don't trigger a sync](/guide/repositories#pushes-don-t-trigger-a-sync).

### A sync fails with an access error

The credential of the person who added the repository no longer works. See [Repository access errors](/guide/repositories#repository-access-errors) for each error.

### A version is missing

The tag isn't a valid version, or `composer.json` is invalid at that commit. See [A version is missing](/guide/repositories#a-version-is-missing).

### Mirrors don't update

Mirrors sync every 4 hours through the scheduler. Check that the `scheduler` container or the cron job is running, and look at the mirror's **Sync History**.

## Web interface

### Sync status doesn't update live

The browser can't reach Reverb.

- Behind a proxy, it connects to `/app` on your domain over HTTPS. Check that the proxy [forwards that path](/self-hosting/docker#reverse-proxy).
- On `localhost` without a proxy, [set the port and scheme](/self-hosting/docker#without-a-proxy).
- The browser console shows the address it tries.

### Links or redirects point to localhost

Set `APP_URL` in `.env` to the address you open Pricore on. Then run `docker compose up -d`, or `php artisan optimize` without Docker.

### A warning says the scheduler isn't running

Start the `scheduler` container, or add the [cron entry](/self-hosting/requirements#background-processes). The warning disappears after the next run.

### Invitations don't arrive

Check the [mail settings](/getting-started/configuration#mail). With Docker, mail variables only work when you [pass them to the containers](/self-hosting/docker#configuration).

## Docker

### A setting in .env has no effect {#env-ignored}

The compose file only passes some variables on. [Add the override file](/self-hosting/docker#configuration), then check what a container receives:

```bash
docker compose exec app printenv MAIL_HOST
```

### The containers keep restarting

Run `docker compose logs app`. The entrypoint prints what it's doing and why it stops, for example because of an [older volume layout](/self-hosting/updating#older-docker-volume-layout).

## Still stuck?

[Open an issue](https://github.com/pricorephp/pricore/issues) with your Pricore version, how you installed it and the relevant log lines. Remove tokens and hostnames first. Report security problems to security@pricore.dev instead.

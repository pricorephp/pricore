---
description: How Pricore stores zip archives of package versions, and how to limit disk usage.
---

# Dist archives

For every package version, Pricore stores a zip archive and tells Composer to download that instead of cloning the repository. Installs are faster, don't need Git or access to your Git server, and keep working when the Git provider is down.

This is on by default and needs no setup. This page explains how archives are stored and how to limit the disk space they take.

## How it works

During a sync, Pricore downloads an archive of each new version from GitHub, GitLab or Bitbucket, or creates one with `git archive` for Generic Git repositories. For packages in a [monorepo](/guide/monorepos), it cuts the package's directory out of the full archive.

The Composer metadata then contains both a `source` and a `dist` for each version:

```json
{
    "name": "acme/billing",
    "version": "1.0.0",
    "source": {
        "type": "git",
        "url": "https://github.com/acme/billing.git",
        "reference": "4f2a9c..."
    },
    "dist": {
        "type": "zip",
        "url": "https://pricore.example.com/acme/dists/acme/billing/1.0.0/4f2a9c....zip",
        "reference": "4f2a9c...",
        "shasum": "da39a3ee5e6b4b0d3255bfef95601890afd80709"
    }
}
```

Composer prefers `dist` and checks the archive against the `shasum` after downloading.

A version is published, or moved to a new commit, only once its archive is stored. Otherwise a `composer.lock` resolved in between would pin the commit without a `dist` entry, and installs would need access to the Git repository. When an archive fails to build:

- a new version is kept out of the Composer metadata;
- a version already published stays on its previous commit and archive;
- the failure is listed in the sync log, and the next sync retries it. After a provider rate limit, the retry runs once the limit resets.

[Uploaded packages](/guide/packages#uploading-packages) are always served from the uploaded archive, and [registry mirrors](/guide/registry-mirrors) store upstream archives when **Mirror dist archives** is on.

## Storage

Archives are stored on the `local` disk, in `storage/app/private`, unless you set `DIST_DISK=s3`. Use S3 or an S3-compatible service when you run Pricore on more than one server; see [Package storage](/getting-started/configuration#package-storage).

With S3, Pricore redirects Composer to a signed S3 URL, so downloads don't pass through Pricore. The links are valid for `DIST_SIGNED_URL_EXPIRY` minutes, 30 by default.

Set `DIST_ENABLED=false` to stop building archives altogether. Composer then clones every package, and monorepo packages can't be installed.

## Branches and lock files

A tag always points to the same commit, but a branch moves. When `main` gets a new commit, Pricore builds a new `dev-main` archive and keeps the previous one.

That previous archive is still needed. `composer.lock` records the exact commit it resolved, and `composer install` downloads that commit. If the old archive were deleted, every lock file pointing to it would fail to install until someone ran `composer update`.

Archives that a branch has moved past are called detached. They are kept forever unless you set a retention period.

## Cleaning up

Two settings limit how many archives are kept. Both are applied by one command:

```bash
php artisan dist:cleanup
```

The command doesn't run on its own. Schedule it yourself, for example daily with cron:

```
0 3 * * * cd /var/www/pricore && php artisan dist:cleanup
```

With Docker, run it with `docker compose exec app php artisan dist:cleanup`.

### Detached branch archives

```bash
DIST_KEEP_DETACHED_DAYS=30
```

Removes archives that stopped being the head of their branch more than 30 days ago. The age is counted from the moment the branch moved on, not from when the archive was built.

::: warning
A lock file that pins a commit older than this window, and not downloaded for `DIST_KEEP_DOWNLOADED_DAYS`, fails to install with a 404. Run `composer update` for that package, or raise the window.
:::

### Old releases

Each package has a `dist_keep_last_releases` setting. When it is above `0`, only the archives of that many most recent stable releases are kept. Dev and pre-release versions aren't affected, and neither are uploaded packages, whose archive is the only copy.

There is no setting for this in the interface yet. Set it in the `packages` table.

### Archives still in use

Both settings above skip archives downloaded within the last `DIST_KEEP_DOWNLOADED_DAYS` days, so lock files still installing them keep working:

```bash
DIST_KEEP_DOWNLOADED_DAYS=90
```

Downloads are recorded at most once a day per archive. Installs served from Composer's local cache never reach Pricore, so they do not count.

Removing an archive doesn't remove the version. Composer falls back to cloning it from Git, which doesn't work for monorepo packages.

## Troubleshooting

**Versions have no archive.** Check that `DIST_ENABLED` is on, and open the sync log on the repository page: archives that failed to build are listed with the provider's error.

**A version disappeared after upgrading.** Versions whose archive had failed to build used to be offered with `source` only. They are now kept out of the Composer metadata until their archive builds. Click **Sync Now** on the repository page to retry them.

**Disk usage keeps growing.** Every push to a branch adds an archive. Set `DIST_KEEP_DETACHED_DAYS` and schedule `dist:cleanup`.

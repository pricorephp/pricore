---
description: Every Pricore artisan command with its options.
---

# Commands

Run commands in the Pricore directory with `php artisan`. With Docker, put `docker compose exec app` in front:

```bash
docker compose exec app php artisan sync:repository --all
```

Add `--help` to any command to see its options.

| Command | Does |
|---------|------|
| [`pricore:install`](#pricore-install) | Creates a user and an organization |
| [`token:create`](#token-create) | Creates an access token |
| [`credentials:add`](#credentials-add) | Stores Git credentials for a user |
| [`sync:repository`](#sync-repository) | Syncs Git repositories |
| [`sync:mirror`](#sync-mirror) | Syncs registry mirrors |
| [`security:sync-advisories`](#security-sync-advisories) | Fetches security advisories |
| [`dist:cleanup`](#dist-cleanup) | Deletes archives past their retention |
| [`pricore:backfill-readmes`](#pricore-backfill-readmes) | Fetches missing READMEs |
| [`pricore:telemetry`](#pricore-telemetry) | Shows the telemetry report |

## pricore:install {#pricore-install}

Asks for a name, email address, password and organization name, and creates both. It also offers to download the security advisories. You can run it again to add another user with an organization.

## token:create {#token-create}

```bash
php artisan token:create --organization=acme --name="Deploy" --expires=never --no-interaction
```

Without `--no-interaction`, it asks for the kind of token first. Personal tokens can only be created that way.

| Option | Value |
|--------|-------|
| `--organization` | Slug or UUID, for an [organization token](/guide/tokens) |
| `--user` | UUID of a user, for a personal token |
| `--name` | Name shown in the token list |
| `--expires` | `never`, `30d`, `90d`, `1y` or `custom` |
| `--publish` | Also allow [publishing uploaded packages](/guide/packages#publishing-from-ci) |

## credentials:add {#credentials-add}

Adds or replaces the [Git credentials](/guide/repositories#github-gitlab-and-bitbucket) of a user. It asks for whatever you leave out.

```bash
php artisan credentials:add you@example.com --provider=github
```

| Option | Value |
|--------|-------|
| `user` | Email address or UUID |
| `--provider` | `github`, `gitlab`, `bitbucket` or `git` |
| `--token` | The token. Leave it out to be asked for it, so it doesn't end up in your shell history. |

## sync:repository {#sync-repository}

```bash
php artisan sync:repository {uuid}
php artisan sync:repository --organization=acme
php artisan sync:repository --all
```

Queues a sync, so Horizon has to be running. `--organization` and `--all` also read the lock files of [projects](/guide/projects) again. Refs whose commit hasn't changed are skipped; `--force` syncs those too.

## sync:mirror {#sync-mirror}

```bash
php artisan sync:mirror {uuid}
php artisan sync:mirror --organization=acme
php artisan sync:mirror --all
```

Mirrors also sync every 4 hours through the scheduler.

## security:sync-advisories {#security-sync-advisories}

Fetches [security advisories](/guide/security-auditing) in a background job. With `--sync` it fetches them in the foreground, and only the package scans are queued. The scheduler runs it every 4 hours.

## dist:cleanup {#dist-cleanup}

Deletes [archives past their retention](/guide/dist-mirroring#cleaning-up). It isn't scheduled; run it from cron if you set a retention period.

## pricore:backfill-readmes {#pricore-backfill-readmes}

Fetches the README of versions that have none, such as those synced before Pricore stored them. If a provider's rate limit is reached, the command says when to run it again to continue.

| Option | Value |
|--------|-------|
| `--repository` | UUID, to limit it to one repository |
| `--chunk` | Versions to load at a time, `50` by default |

## pricore:telemetry {#pricore-telemetry}

Shows whether [telemetry](/self-hosting/telemetry) is on and the exact report. `--send` sends it right away.

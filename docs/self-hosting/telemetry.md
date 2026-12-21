---
description: What the anonymous daily report contains, and how to turn it off.
---

# Telemetry

Once a day, every self-hosted Pricore installation sends a small anonymous report to `https://telemetry.pricore.dev/v1/report`. It tells us which versions are in use, which databases and features to keep supporting, and roughly how large installations are. It never contains package names, repository URLs, organization names, e-mail addresses, tokens, hostnames or your `APP_URL`.

The [scheduler](/self-hosting/) sends the report. If it isn't running, Pricore queues the report after a request once the last one is more than a day old, so the queue worker still has to run. Pricore Cloud doesn't send reports.

## What is sent

```json
{
  "schema": 1,
  "instance_id": "3f6c1d2e-8a4b-4c1f-9e2d-7b5a0c9d1e42",
  "pricore_version": "1.14.2",
  "php_version": "8.4",
  "install_method": "docker",
  "os": "linux",
  "arch": "x86_64",
  "database": "sqlite",
  "queue": "redis",
  "dist_disk": "local",
  "features": {
    "dist": true,
    "mcp": true,
    "reverb": true,
    "mail": true,
    "github_oauth": false,
    "gitlab_oauth": false,
    "on_demand_mirrors": true
  },
  "counts": {
    "users": "6-10",
    "organizations": "1",
    "repositories": { "github": "11-25", "gitlab": "0", "bitbucket": "0", "git": "1" },
    "packages": { "repository": "26-50", "mirror": "101-250", "upload": "0" },
    "versions": "251-1000",
    "downloads_30d": "1000+",
    "access_tokens": "6-10"
  }
}
```

| Field | Contains |
|-------|----------|
| `schema` | The version of this format |
| `instance_id` | A random UUID created on the first report and stored in the database. It isn't derived from your key, URL or hostname, and only tells reports from the same installation apart |
| `pricore_version` | The Pricore version, or `dev` when running from source without one |
| `php_version` | PHP major and minor version |
| `install_method` | `docker` for the official image, otherwise `source` |
| `os`, `arch` | Operating system family and CPU architecture |
| `database` | `sqlite`, `mysql`, `mariadb`, `pgsql` or `sqlsrv` |
| `queue`, `dist_disk` | The queue driver, and the storage driver archives are kept on, such as `local` or `s3`. Names you configured them under are never sent, and drivers Laravel doesn't ship are reported as `unknown` |
| `features` | Whether dist archives, the MCP server, Reverb, mail, GitHub and GitLab sign-in, and on-demand mirrors are enabled |
| `counts` | Users, organizations, repositories per provider, packages per source, package versions, downloads in the last 30 days, and access tokens that haven't expired |

Counts are never exact. Each is sent as one of these ranges: `0`, `1`, `2-5`, `6-10`, `11-25`, `26-50`, `51-100`, `101-250`, `251-1000` or `1000+`.

[`BuildTelemetryReportAction`](https://github.com/pricorephp/pricore/blob/main/app/Domains/Telemetry/Actions/BuildTelemetryReportAction.php) builds the report, and is the source of truth for what it contains.

## What is stored

The telemetry service stores the report and the country Cloudflare derives from the request. Your IP address is not stored: it is only used to rate-limit requests. Reports are deleted after 13 months.

## Seeing the report

To see whether telemetry is on and the exact JSON your installation sends:

```bash
php artisan pricore:telemetry
```

Add `--send` to send it right away and see whether it was accepted.

## Turning it off

Set `PRICORE_TELEMETRY=false` in your `.env`, or in the environment of the `app`, `horizon` and `scheduler` containers with Docker, and restart Pricore. No reports are sent after that.

This doesn't affect the update check, which reads Pricore's releases from GitHub to show when a new version is available.

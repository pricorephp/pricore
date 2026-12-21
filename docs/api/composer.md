---
description: The Composer v2 endpoints Pricore serves, and the endpoint to upload package versions from CI.
---

# Composer API

Composer uses these endpoints to find and download packages. They follow the [Composer v2 repository](https://getcomposer.org/doc/05-repositories.md#composer) format, so you rarely call them yourself, except to [upload a package version](#upload-a-package-version).

## Authentication

These endpoints require an access token that carries the `composer` scope, unless the organization has [anonymous access](/guide/tokens#anonymous-access) on. Publishing always requires a token. Two methods are supported:

### HTTP Basic

Use `token` as the username and your access token as the password:

```bash
curl -u "token:YOUR_ACCESS_TOKEN" https://pricore.example.com/acme/packages.json
```

### Bearer token

Alternatively, use the Bearer token format:

```bash
curl -H "Authorization: Bearer YOUR_ACCESS_TOKEN" https://pricore.example.com/acme/packages.json
```

## Package list

Returns the root configuration for an organization's Composer repository.

```
GET /{organization}/packages.json
```

**Response:**

```json
{
    "metadata-url": "https://pricore.example.com/acme/p2/%package%.json",
    "available-packages": ["acme/billing", "acme/utils"],
    "notify-batch": "https://pricore.example.com/acme/notify-batch",
    "security-advisories": {
        "metadata": false,
        "api-url": "https://pricore.example.com/acme/api/security-advisories"
    }
}
```

| Field | Description |
|-------|-------------|
| `metadata-url` | URL template Composer uses to resolve individual package metadata |
| `available-packages` | Every package in this repository, so Composer doesn't ask for others. Left out when the organization has an [on-demand mirror](/guide/registry-mirrors#mirroring-packagist). |
| `notify-batch` | URL where Composer sends download notifications after installing packages |
| `security-advisories` | Where `composer audit` asks for advisories |

Responses include caching headers (`Cache-Control`, `ETag`, `Last-Modified`). Clients can send `If-None-Match` with a previously received `ETag` to receive a `304 Not Modified` response when content hasn't changed.

## Package metadata

Returns metadata for all stable versions of a specific package.

```
GET /{organization}/p2/{vendor}/{package}.json
```

**Response:**

```json
{
    "packages": {
        "vendor/package-name": [
            {
                "name": "vendor/package-name",
                "version": "1.0.0",
                "version_normalized": "1.0.0.0",
                "type": "library",
                "require": {
                    "php": "^8.2"
                },
                "autoload": {
                    "psr-4": {
                        "Vendor\\Package\\": "src/"
                    }
                }
            }
        ]
    },
    "minified": "composer/2.0"
}
```

Responses use **minified metadata** (`"minified": "composer/2.0"`) from the Composer 2 specification: only the first version has all keys, and later ones leave out keys that are the same as in the version before.

Responses include caching headers (`Cache-Control`, `ETag`, `Last-Modified`). Clients can send `If-None-Match` with a previously received `ETag` to receive a `304 Not Modified` response when content hasn't changed.

## Dev version metadata

Returns metadata for dev versions only.

```
GET /{organization}/p2/{vendor}/{package}~dev.json
```

Same response format and caching behavior as the stable endpoint, filtered to dev versions (e.g., `dev-main`).

## Download notifications

Receives download notifications from Composer after packages are installed.

```
POST /{organization}/notify-batch
```

**Request body:**

```json
{
    "downloads": [
        { "name": "vendor/package", "version": "1.0.0" },
        { "name": "vendor/other-package", "version": "2.3.1" }
    ]
}
```

**Response:** `204 No Content`

Composer calls this endpoint automatically when the `notify-batch` URL is present in the root `packages.json`. Download counts are tracked per package version. A request holds at most 1000 downloads.

Without a token, allowed by anonymous access, only the organization's own packages are counted, and one IP address can send 60 requests per minute to an organization before receiving `429 Too Many Requests`.

## Malware list

Returns the package versions listed as [malware](/guide/security-auditing#malware), for Composer 2.10 and later. The root `packages.json` refers to it under `filter` when the organization has a registry mirror and blocks malware. Metadata of a listed package has the same information in its own `filter` key.

```
GET /{organization}/malware-summary.json
```

**Response:**

```json
{
    "filter": {
        "malware": {
            "vendor/package": "1.0.2|1.0.3"
        }
    }
}
```

## Security advisories

Returns known security advisories for the requested packages. This endpoint is compatible with `composer audit`.

```
POST /{organization}/api/security-advisories
```

**Request body:**

```json
{
    "packages": ["monolog/monolog", "symfony/http-kernel"]
}
```

**Response:**

```json
{
    "advisories": {
        "monolog/monolog": [
            {
                "advisoryId": "PKSA-abcd-1234",
                "packageName": "monolog/monolog",
                "title": "Remote code execution via log injection",
                "link": "https://github.com/advisories/GHSA-xxxx",
                "cve": "CVE-2024-12345",
                "affectedVersions": ">=1.0,<1.5.2",
                "sources": [
                    { "name": "GitHub", "remoteId": "GHSA-xxxx-yyyy-zzzz" }
                ],
                "reportedAt": "2024-01-15T00:00:00+00:00",
                "composerRepository": "https://packagist.org",
                "severity": "high"
            }
        ]
    }
}
```

| Field | Description |
|-------|-------------|
| `advisoryId` | Unique identifier from the advisory source |
| `packageName` | Composer package name |
| `title` | Short description of the vulnerability |
| `link` | URL to the full advisory disclosure |
| `cve` | CVE identifier, if assigned |
| `affectedVersions` | Composer version constraint describing affected versions |
| `sources` | List of advisory sources with their remote identifiers |
| `reportedAt` | ISO 8601 timestamp of when the advisory was reported |
| `composerRepository` | The registry the advisory originates from |
| `severity` | One of `critical`, `high`, `medium`, `low`, or `unknown` |

Packages with advisories are included in the response with their advisory list. Packages without advisories are omitted. If no requested packages have advisories, `advisories` is an empty object.

## Upload a package version

Publishes a zip archive as a version of an existing [uploaded package](/guide/packages#uploading-packages). Requires a token with the `composer` and `write:packages` scopes (**Allow publishing packages**); personal tokens also require their owner to be an owner or admin of the organization.

```
POST /{organization}/api/packages/upload
```

**Request** (`multipart/form-data`):

| Field | Description |
|-------|-------------|
| `archive` | The `.zip` to publish, with `composer.json` at its root or in a single top-level directory. |
| `version` | Optional. The version to publish; defaults to `version` in `composer.json`. |

```bash
curl -H "Authorization: Bearer YOUR_TOKEN" \
  -F archive=@package.zip \
  -F version=1.4.0 \
  https://pricore.example.com/{organization}/api/packages/upload
```

**Response** (`201 Created`, or `200 OK` when the identical archive was already published as this version):

```json
{
    "result": "added",
    "package": "acme/moodle-plugin",
    "version": "1.4.0",
    "version_normalized": "1.4.0.0",
    "dist": {
        "url": "https://pricore.example.com/acme/dists/acme/moodle-plugin/1.4.0/3f7a...e1.zip",
        "shasum": "3f7a...e1",
        "size": 48213
    }
}
```

`result` is `added`, `replaced` (a dev version was overwritten) or `unchanged`.

**Errors** are returned as JSON with a `message`:

| Status | Reason |
|--------|--------|
| `403` | The token can't publish |
| `404` | The package doesn't exist yet; create it by uploading its first version in the web app |
| `409` | The package is synced from a repository or mirror, or the release already exists with a different archive |
| `422` | The archive is invalid: not a zip, no or invalid `composer.json`, unsafe paths, a missing or invalid version, or too large |
| `429` | Too many uploads with this token; the default limit is 30 per minute |

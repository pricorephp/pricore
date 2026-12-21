---
description: Automate Pricore over HTTP, with authentication, scopes, pagination and errors of the REST API.
---

# REST API

Manage organizations, repositories, packages, members, mirrors and access tokens over HTTP. An installer can, for example, create a Composer token and connect a repository without anyone opening the web interface.

- **Base URL:** `https://pricore.example.com/api/v1`
- **Format:** JSON. Send `Accept: application/json`.
- **Rate limit:** 120 requests per minute per token.
- **OpenAPI:** the [specification](/openapi.json){target="_blank"} covers every endpoint. Your own Pricore serves an interactive version at `/docs/api`, for signed-in users.

| Resource | What you can do |
|----------|-----------------|
| [User](/api/rest/user) | Read your profile and organizations, manage personal tokens |
| [Organizations](/api/rest/organizations) | List, create, update and delete organizations |
| [Members](/api/rest/members) | Manage members and invitations |
| [Repositories](/api/rest/repositories) | Connect Git repositories and sync them |
| [Packages](/api/rest/packages) | List and delete packages and versions |
| [Mirrors](/api/rest/mirrors) | Add, sync and remove registry mirrors |
| [Tokens](/api/rest/tokens) | Manage organization tokens |

Composer itself uses the [Composer API](/api/composer), which is also where you upload package versions. Git providers call the [webhooks](/api/webhooks).

## Authentication

Send an access token as a Bearer token:

```bash
curl -H "Authorization: Bearer YOUR_TOKEN" \
     -H "Accept: application/json" \
     https://pricore.example.com/api/v1/user
```

Two kinds of token work:

- **Personal access tokens** act as your user and can reach every organization you belong to. Create them under **Settings** > **Access Tokens**, or via `POST /api/v1/user/tokens`.
- **Organization tokens** are scoped to a single organization and act with admin rights there. Create them under the organization's token settings, or via `POST /api/v1/organizations/{organization}/tokens`. Deleting the organization, changing its slug and adding repositories from a Git provider (which uses your own Git credentials) need a personal access token.

## Scopes

Every token carries a set of scopes that limit what it can do. Requests are checked against both the token's scopes **and** your role in the organization, so a personal token can never exceed its owner's permissions. In an organization where you are a [Viewer](/guide/organizations#roles), a personal token only keeps its `read:*` scopes. A token can only grant scopes it holds itself. Tokens created before scopes existed can only install packages (`composer`).

| Scope | Grants |
|-------|--------|
| `composer` | Composer registry access (package resolution & downloads) |
| `read:organizations` / `write:organizations` / `delete:organizations` | View / create & update / delete organizations |
| `read:repositories` / `write:repositories` / `delete:repositories` | View / add, sync & update package paths / delete repositories |
| `read:packages` / `write:packages` / `delete:packages` | View / [publish uploaded versions](/api/composer#upload-a-package-version) / delete packages & versions |
| `read:members` / `write:members` | View / manage members & invitations |
| `read:mirrors` / `write:mirrors` / `delete:mirrors` | View / add & sync / delete mirrors |
| `read:tokens` / `write:tokens` | View / create & revoke access tokens |

## Example

Connect a Git repository with an SSH key, and start its first sync:

```bash
curl -X POST https://pricore.example.com/api/v1/organizations/acme/repositories \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"provider": "git", "repo_identifier": "git@git.example.com:acme/billing.git", "ssh_key_uuid": "0198f3a2-7c41-7e0b-9d53-1f6a2b8c4e10"}'
```

## Pagination

List endpoints return 25 items at a time. Use `?page=` and `?per_page=`, up to 100:

```json
{
    "data": [],
    "links": [
        { "url": null, "label": "&laquo; Previous", "page": null, "active": false },
        { "url": "https://pricore.example.com/api/v1/organizations?page=1", "label": "1", "page": 1, "active": true }
    ],
    "meta": {
        "current_page": 1,
        "last_page": 2,
        "per_page": 25,
        "total": 42,
        "next_page_url": "https://pricore.example.com/api/v1/organizations?page=2",
        "prev_page_url": null
    }
}
```

`meta` also has `from`, `to`, `path`, `first_page_url` and `last_page_url`. The URLs leave out `per_page`, so add it to every request yourself.

## Errors

Errors have a `message`. Validation errors also list the problems per field:

```json
{
    "message": "The name field is required.",
    "errors": {
        "name": ["The name field is required."]
    }
}
```

| Status | Meaning |
|--------|---------|
| `401` | The token is missing, invalid, expired or revoked |
| `403` | The token lacks the scope, or your role doesn't allow it |
| `404` | It doesn't exist, or it belongs to another organization |
| `422` | The request is invalid |
| `429` | Too many requests with this token |

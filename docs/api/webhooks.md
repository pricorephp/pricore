---
description: The endpoints Git providers call to start a sync, their events and how each one is verified.
---

# Webhooks

Git providers call these endpoints after a push, and Pricore then syncs the repository. For GitHub, GitLab and Bitbucket, Pricore registers the webhook itself. See [Webhooks](/guide/repositories#webhooks) for setting them up and solving problems.

Every endpoint answers `200` with a `message`, and `403` when the signature or secret is missing or wrong. Events that aren't listed are ignored.

## GitHub

```
POST /webhooks/github/{repository-uuid}
```

Receives `push`, `release`, `delete` and `ping` events from GitHub. Pricore registers this webhook when the repository is added.

Requires webhook signature verification via the `X-Hub-Signature-256` header.

**Supported events:**

| Event | Action |
|-------|--------|
| `ping` | Returns 200 OK |
| `push` | Triggers repository sync |
| `release` | Triggers repository sync |
| `delete` | Triggers repository sync, which removes versions of deleted tags and branches |

## GitLab

```
POST /webhooks/gitlab/{repository-uuid}
```

Receives push and tag push events from GitLab. Triggers an automatic repository sync when new commits or tags are pushed.

Requires webhook token verification via the `X-Gitlab-Token` header (plain text comparison).

**Supported events:**

| Event | Action |
|-------|--------|
| `Push Hook` | Triggers repository sync |
| `Tag Push Hook` | Triggers repository sync |

## Bitbucket

```
POST /webhooks/bitbucket/{repository-uuid}
```

Receives push and ref change events from Bitbucket. Triggers an automatic repository sync when new commits or tags are pushed.

Requires webhook signature verification via the `X-Hub-Signature` header (HMAC-SHA256).

**Supported events:**

| Event | Action |
|-------|--------|
| `repo:push` | Triggers repository sync |
| `repo:refs_changed` | Triggers repository sync |

## Generic Git

```
POST /webhooks/git/{repository-uuid}
```

Triggers a repository sync for Generic Git repositories. Unlike the other providers, this webhook has to be configured by hand on your Git server; see [Generic Git webhooks](/guide/repositories#generic-git-webhooks).

**Authentication:** send the secret in one of these ways:

| Method | Header / Parameter |
|--------|-------------------|
| Bearer token | `Authorization: Bearer YOUR_SECRET` |
| Custom header | `X-Webhook-Token: YOUR_SECRET` |
| Query parameter | `?token=YOUR_SECRET` |

**Response:** `200 OK`

```json
{
    "message": "Sync dispatched."
}
```

---
description: Replace a Satis instance with Pricore, step by step.
---

# Migrate from Satis

Satis builds static files from the list in `satis.json`. In Pricore, each entry of that list becomes a repository, and webhooks replace the scheduled rebuild. Read [the general order](/migrate/) first.

## What maps to what

| Satis | Pricore |
|-------|---------|
| `repositories` with type `vcs` or `git` | [Repositories](/guide/repositories), added one by one or with **Import Repositories** |
| `repositories` with type `composer` | [Registry mirrors](/guide/registry-mirrors) |
| `repositories` with type `artifact` or `package` | [Uploaded packages](/guide/packages#uploading-packages) |
| `archive` | On by default, see [Dist archives](/guide/dist-mirroring) |
| HTTP authentication in your web server | [Access tokens](/guide/tokens) |
| `satis build` in cron or CI | [Webhooks](/guide/repositories#webhooks) |

## Steps

1. Add a Git credential under **Settings** > **Git Providers**, or an [SSH key](/guide/ssh-keys) for other Git servers.
2. Add the repositories from `satis.json`. **Import Repositories** adds many from the same provider at once.
3. Compare the package lists. Anything missing has no repository in Pricore yet.
4. For what remains, [add Satis as a mirror](/guide/registry-mirrors#adding-a-mirror) with your Satis URL and **All packages**. If Satis is on a private network, [allow its hostname](/guide/registry-mirrors#private-networks) first.
5. [Switch your projects](/migrate/#switching-a-project).
6. Stop the Satis build job. A mirror of Satis needs Satis to stay online for new versions; the versions and archives already imported stay in Pricore when you remove the mirror.

`require` and `require-all` in `satis.json` limit which versions are published. Pricore publishes every valid tag and branch.

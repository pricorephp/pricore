---
description: Move your private packages from Private Packagist to a Pricore server you host yourself.
---

# Migrate from Private Packagist

Private Packagist reads your packages from Git, so Pricore can build the same versions from the same repositories. Read [the general order](/migrate/) first.

## What maps to what

| Private Packagist | Pricore |
|-------------------|---------|
| Organization | [Organization](/guide/organizations) |
| Packages synchronized from a Git provider | [Repositories](/guide/repositories) |
| Multi-package repositories | [Monorepos](/guide/monorepos) |
| Custom JSON and artifact packages | [Uploaded packages](/guide/packages#uploading-packages) |
| Mirrored third-party repositories | [Registry mirrors](/guide/registry-mirrors) |
| Authentication tokens | [Access tokens](/guide/tokens) |

Check one difference before you move: a Pricore token gives access to every package of an organization. If people or customers may only see some packages, give each group its own organization.

## Steps

1. Create an organization in Pricore and [invite your team](/guide/organizations#members).
2. Add your Git credentials, then **Import Repositories** to add your repositories.
3. If Private Packagist also served packages from Packagist, [mirror Packagist on demand](/guide/registry-mirrors#mirroring-packagist).
4. Recreate mirrors of vendor registries, with the credentials you have for them.
5. Replace the tokens in CI and on your servers. The host changes from `repo.packagist.com` to your own, so both can sit in one `auth.json` during the move.
6. [Switch your projects](/migrate/#switching-a-project). Projects that have `"packagist.org": false` need the Packagist mirror from step 3, or that line removed.

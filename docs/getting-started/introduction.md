---
description: The parts of Pricore and what happens between a git push and a composer install.
---

# How Pricore works

Pricore is a Composer repository for your private packages. It reads them from your Git repositories, keeps a zip archive of every version, and serves both to Composer. You run it on your own server.

<SyncFlow />

1. You push a tag or a commit. Your Git provider tells Pricore through a webhook.
2. Pricore reads the `composer.json` of every new tag and branch. Tag `v1.4.0` becomes release `1.4.0`, and branch `main` becomes `dev-main`.
3. For each version, Pricore stores a zip archive, so installs don't need access to your Git server.
4. Composer asks Pricore for the package, authenticates with a token, and downloads the archive.

## The parts

| Part | What it is |
|------|------------|
| [Organization](/guide/organizations) | A Composer repository with its own URL, members, packages and tokens. Most teams need one. |
| [Repository](/guide/repositories) | A Git repository that Pricore syncs packages from. |
| [Package](/guide/packages) | What you `composer require`. It comes from a repository, a mirror or an uploaded zip. |
| [Mirror](/guide/registry-mirrors) | Another Composer registry, such as Satis or Packagist, whose packages Pricore also serves. |
| [Access token](/guide/tokens) | What Composer and the REST API authenticate with. |

## What you need

Pricore is a Laravel application. The [Docker image](/self-hosting/docker) contains everything it needs, and SQLite is enough for most teams. If you'd rather not host it yourself, [Pricore Cloud](https://pricore.dev) runs it for you.

Next, [install your first package](/getting-started/quickstart).

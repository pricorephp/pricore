---
description: Move your organization, packages and projects from Repman or Repman Cloud to Pricore.
---

# Migrate from Repman

Repman and Pricore both build packages from Git and both use organizations with tokens, so most settings have a direct counterpart. Read [the general order](/migrate/) first.

::: warning Repman Cloud is offline
[Repman Cloud shut down on December 18, 2026](https://repman.io/). You can't add it as a mirror anymore, but you can still move: see [If your Repman is already offline](#if-your-repman-is-already-offline).
:::

## What maps to what

| Repman | Pricore |
|--------|---------|
| Organization, with its own subdomain | [Organization](/guide/organizations), with its own path: `pricore.example.com/acme` |
| Packages from GitHub, GitLab, Bitbucket or Git | [Repositories](/guide/repositories) |
| Packagist proxy | [Packagist mirror](/guide/registry-mirrors#mirroring-packagist), if on-demand mirrors are turned on |
| Organization tokens | [Organization tokens](/guide/tokens) |
| Security scanner | [Security auditing](/guide/security-auditing) |

## Steps

1. Create the organization in Pricore and add your repositories. **Import Repositories** adds several at once.
2. If your projects used the Repman proxy plugin, remove it from each project and from your global Composer setup:

    ```bash
    composer remove repman-io/composer-plugin
    composer global remove repman-io/composer-plugin
    ```

    Composer then downloads public packages from Packagist itself. To serve them through Pricore instead, add a [Packagist mirror](/guide/registry-mirrors#mirroring-packagist).
3. [Switch your projects](/migrate/#switching-a-project). The repository URL changes from a subdomain to a path. The username stays `token`.
4. Remove the Repman webhooks from your Git provider and revoke Repman's access to your account. Pricore registers its own webhooks.

## If your Repman is already offline

Your packages can be rebuilt without it, because their versions come from the tags and branches in Git.

- **Keep `composer.lock`.** Once the packages are in Pricore and the repository URL is changed, `composer update --lock` replaces the download URLs and keeps the locked versions. It doesn't contact the old registry.
- **A locked version is missing in Pricore.** Its tag was probably deleted from Git. Push the tag again on the commit that `composer.lock` lists as `reference`, then sync the repository.
- **A package has no Git repository you can reach.** Look for a copy in the directory shown by `composer config --global cache-files-dir`, or in the `vendor` directory of a running project. [Upload it](/guide/packages#uploading-packages) as a zip.

Test the result with a clean install, for example in CI. On your own machine, Composer's cache can hide a missing package.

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
2. In each project, replace the Repman repository in `composer.json` with your Pricore URL. The URL changes from a subdomain to a path, and the username stays `token`.
3. If a project used the Repman proxy, take that out of `composer.json` too:
    - Remove the proxy from `repositories`, such as `https://repo.repman.io`, together with `"packagist": false` or `"packagist.org": false`. Otherwise Composer can't find public packages.
    - Remove `extra.repman` and the proxy plugin. The plugin can be installed globally as well:

    ```bash
    composer remove repman-io/composer-plugin --no-update --no-plugins
    composer global remove repman-io/composer-plugin --no-plugins
    ```

    Composer then downloads public packages from Packagist itself. To serve them through Pricore instead, add a [Packagist mirror](/guide/registry-mirrors#mirroring-packagist).
4. [Update the lock file](/migrate/#switching-a-project) of each project.
5. Remove the Repman webhooks from your Git provider and revoke Repman's access to your account. Pricore registers its own webhooks.

## If your Repman is already offline

Your packages can be rebuilt without it, because their versions come from the tags and branches in Git.

- **Keep `composer.lock`.** It lists the versions you run now. Change the repository URL first, then [update each private package to its locked version](/migrate/#switching-a-project). Composer doesn't need the old registry for that.
- **A locked version is missing in Pricore.** Its tag was probably deleted from Git. Push the tag again on the commit that `composer.lock` lists as `reference`, then sync the repository.
- **A package has no Git repository you can reach.** Look for a copy in the directory shown by `composer config --global cache-files-dir`, or in the `vendor` directory of a running project. [Upload it](/guide/packages#uploading-packages) as a zip, then update that package in your projects, because the new archive has its own reference in the lock file.

Test the result with a clean install, for example in CI. On your own machine, Composer's cache can hide a missing package.

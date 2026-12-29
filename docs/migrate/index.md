---
description: Move your private packages from Satis, Private Packagist or Repman to Pricore.
---

# Migrate to Pricore

You can move without a day on which everything has to switch. Pricore runs next to your current registry until every project uses the new URL.

- [From Satis](/migrate/satis)
- [From Private Packagist](/migrate/private-packagist)
- [From Repman](/migrate/repman)

## The order that works

1. **Add your Git repositories first.** Pricore rebuilds every version from your tags and branches.
2. **Then add the old registry as a mirror**, for packages that have no Git repository you can connect.
3. **Create tokens** for your developers, CI and servers.
4. **Switch projects one by one**, and turn the old registry off when nothing uses it anymore.

::: warning Repositories before mirrors
A package keeps the source it was first added from. If a mirror imports `acme/billing` first, adding its Git repository later doesn't take the package over. Delete the mirrored package, then sync the repository.
:::

## Switching a project

Change the repository URL in `composer.json`:

```json
{
    "repositories": [
        { "type": "composer", "url": "https://pricore.example.com/acme" }
    ]
}
```

Add the [token](/guide/tokens#configuring-composer). Then look up which versions of your private packages are locked:

```bash
composer show --locked "acme/*"
```

Update those packages to exactly the same versions. Composer keeps the versions and replaces the download URLs:

```bash
composer update acme/billing:1.4.2 acme/mailer:2.0.1
```

For a package on a branch, such as `dev-main`, leave out the version. It moves to the latest commit of that branch.

Check the `dist` URL of your private packages in `composer.lock`: none should point to the old registry anymore.

::: tip
From Composer 2.11.4, `composer update --lock` does this for all tagged packages from Git at once. Older versions leave their download URLs unchanged.
:::

Keep the old registry online until every branch and deployment you still need has a lock file with the new URLs.

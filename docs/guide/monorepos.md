---
description: Publish several Composer packages from one Git repository, together or with their own tags.
---

# Monorepos

A repository can hold several packages, each with its own `composer.json` in a subdirectory. List the directories under **Package paths**, when you add the repository or later on its **Edit** page. Each line is a path relative to the repository root:

| Path | Selects |
|------|---------|
| `packages/billing` | That directory |
| `packages/*` | Every directory directly under `packages` |
| `*` | Every directory in the repository root |
| `.` | The repository root |

When package paths are set, the root `composer.json` is only used if you list `.`. In most monorepos the root `composer.json` is for development, not a package to publish, so leaving it out is usually right.

## What to expect

- Every branch and version tag produces a version of each package that exists at that commit. A package added later has no versions at older tags.
- If a package disappears from a branch, its version for that branch is removed. If its `composer.json` is invalid, the existing version stays.
- Composer can't install a subdirectory from Git, so these packages are only installable from [dist archives](/guide/dist-mirroring). A version becomes available once its archive is built. Keep `DIST_ENABLED` on.
- Changing the paths starts a full sync. Packages that no longer match any path are deleted, together with their versions and archives.

## Releasing packages separately

By default, a tag such as `v2.0.0` releases every package in the repository at that version. To release packages on their own, set a **Tag format** on the repository's **Edit** page:

| Format | Example tag | Releases |
|--------|-------------|----------|
| `{package}@{version}` | `billing@1.2.0` | `acme/billing` 1.2.0 |
| `{package}-{version}` | `billing-v1.2.0` | `acme/billing` v1.2.0 |
| `{path}/{version}` | `packages/billing/v1.2.0` | The package in `packages/billing`, v1.2.0 |
| `release/{name}/{version}` | `release/acme/billing/1.2.0` | `acme/billing` 1.2.0 |

`{package}` is the package name without the vendor, `{name}` the full name and `{path}` the package directory. A format contains `{version}`, one of the other three, and at least one character between them. `{package}@{version}` is what Changesets, Lerna and Nx create, and `{package}-{version}` is what release-please creates.

- Plain version tags keep releasing every package, so you can combine both styles. When a package gets the same version from both, its own tag wins.
- Branches are shared: `main` gives every package a `dev-main` version.
- Tags that are neither a version nor in the format are ignored.
- The **Edit** page shows which package and version the repository's recent tags would release before you save.
- Changing the format starts a full sync, and removes versions from tags that no longer match.

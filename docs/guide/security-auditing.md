# Security Auditing

Pricore downloads the security advisories that [Packagist publishes](https://packagist.org/apidoc#list-security-advisories) and checks your packages against them. It also serves those advisories to `composer audit`.

## What gets flagged

Each package version is checked in two ways:

- **Direct:** the package itself is named in an advisory, and the version falls in the affected range. This applies to packages you mirror from elsewhere, and to your own packages if they are published on Packagist.
- **Dependency:** a package in `require` or `require-dev` has an advisory, and the version constraint allows an affected version.

A dependency match says that a project *could* end up with a vulnerable version, not that it does. `"guzzlehttp/guzzle": "^7.0"` matches an advisory for `7.4.0` even though Composer would install a fixed release. Run `composer audit` in the project to see what is actually installed.

## Where to see results

The **Security** page of an organization lists vulnerable packages with counts per severity, and can be filtered by severity. With a [registry mirror](/guide/registry-mirrors), it can also show only your own packages or only mirrored ones, and mirrored packages are labelled with their mirror. It only looks at the latest stable release of each package and the dev versions of your own packages, because older releases are rarely what's being worked on and a mirrored package's dev branches belong to its maintainers.

On a package page, every version shows a badge with its highest severity. Open a version to see each advisory with its CVE, severity, a link to the disclosure and, for dependency matches, the dependency that caused it.

When a scan finds new vulnerabilities in the latest stable release of a package or a dev version of one of your own packages, it appears in the organization's activity and owners and admins get an email. Findings are collected for 10 minutes and sent as one email, so a sync that scans many packages, such as a mirror sync, doesn't send one per package.

## Malware

Packagist publishes a list of package versions that were reported as malware. Pricore updates its copy every 15 minutes and applies it to [mirrored packages](/guide/registry-mirrors):

- Versions on the list are left out of the package metadata, so `composer update` picks another version.
- Downloading their archive from Pricore fails with HTTP 410, also when an existing `composer.lock` asks for it.
- Composer 2.10 and later gets the list from Pricore too, and blocks these versions itself.

The **Security** page shows which mirrored packages have versions on the list and how often those were installed. When a version that was already installed is added to the list, owners and admins get an email.

Your own packages are never blocked, even if one shares its name with a package on the list.

::: warning
Pricore can only refuse downloads it serves, so an existing `composer.lock` that names a blocked version can still get past it in two cases:

- **Mirror dist archives** is turned off for the mirror, so Composer downloads from the upstream registry.
- The project uses a Composer version before 2.10, which can clone the package from its source repository when the archive is refused.

Composer 2.10 and later blocks the version in both cases, unless its malware policy is turned off.
:::

## Cooldown

Composer 2.11 can hold back versions that were [published recently](https://getcomposer.org/doc/06-config.md#cooldown). Pricore provides the publication time this needs. For your own packages that is when Pricore first saw the version, or the commit its tag was moved to, rather than a date from Git. For mirrored packages it is the time the upstream registry reports, if it does.

A repository you just added is therefore new to Composer as well. Add your packages to the [`ignore` list](https://getcomposer.org/doc/06-config.md#cooldown) of the policy if they should not wait.

## Settings

Under **Organization Settings** > **Security**, admins and the owner can turn off scanning, only the emails, or blocking malware. All are on by default. With malware blocking off, Pricore also stops passing the list on to Composer, so Composer no longer blocks these versions from your registry either.

## When scans run

- Pricore fetches new advisories every 4 hours. Most runs only fetch changes. Once a day all advisories are downloaded and compared, so findings for withdrawn advisories disappear.
- When advisories were added or changed, all packages are scanned again.
- After a repository or mirror sync, the new and changed versions are scanned.
- **Scan Now** on the Security page scans the organization immediately, with the advisories already downloaded.

The Security page shows a warning when advisories have never been downloaded, the last download failed, or the last successful one is more than 12 hours old. The cause of a failed download is in the application log.

To fetch advisories by hand:

```bash
php artisan security:sync-advisories         # as a background job
php artisan security:sync-advisories --sync  # in the foreground
```

Both queue the package scans, so a queue worker has to be running.

## composer audit

Pricore's `packages.json` tells Composer where to find advisories, so `composer audit` checks packages installed from Pricore without any configuration. Packages installed from other repositories, such as Packagist, are checked against those repositories as usual.

```bash
composer audit
```

See the [API reference](/api/#security-advisories) for the endpoint.

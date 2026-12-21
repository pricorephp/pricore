---
description: Serve packages from Packagist, Satis or another Composer registry through Pricore.
---

# Registry mirrors

A registry mirror imports the packages of another Composer registry into your organization. Use it to bring packages from an existing Satis instance or a vendor's private registry into Pricore, so your projects need only one repository and one token.

Mirrors are managed by admins and the owner under **Organization Settings** > **Registry Mirrors**.

## Adding a mirror

Click **Add Mirror** and choose **Other registry**. To add Packagist, see [Mirroring Packagist](#mirroring-packagist). Then fill in:

<Screenshot name="add-mirror" alt="The dialog to add a registry mirror, with name, registry URL, packages, authentication and archive settings" :width="1300" :height="1225" />

- **Name**, such as "Internal Satis".
- **Registry URL**: the URL Composer would use, where `packages.json` lives.
- **Packages**: **All packages** imports everything the registry lists on each sync. **On demand** imports a package only when Composer first asks for it. See [Mirroring Packagist](#mirroring-packagist).
- **Authentication**: none, HTTP Basic (username and password), or a Bearer token.
- **Mirror dist archives**: download every archive into Pricore. Leave this on unless you have a reason not to; without it, Composer downloads from the upstream registry and every developer needs credentials for it.
- **Download archives on first install**: fetch each archive from the upstream registry the first time Composer downloads it, instead of during every sync. Use this for large registries where you only install a small part of the packages. Later installs of that version are served from Pricore.

The first sync starts right away. Mirrored packages appear in the package list and install like any other package. Their page says which mirror they come from.

## Supported registries

Pricore reads registries that serve a `packages.json` in one of these forms:

- Packages listed inline in `packages.json`, as Satis does by default.
- Packages split over `includes` files.
- Composer v2 metadata with a `metadata-url`. To import all packages, the registry must also list them under `available-packages`. Registries that don't, such as Packagist, can be mirrored on demand.

## Mirroring Packagist

Click **Add Mirror** and choose **Packagist**. Pricore then serves every public package your projects use, alongside your private ones:

- Once an organization has an on-demand mirror, its `packages.json` no longer lists its packages, so Composer asks Pricore for every dependency.
- A package Pricore doesn't have yet is imported from the mirror on the first request with a token. Requests without one, allowed by [anonymous access](/guide/tokens#anonymous-access), only get packages that were already imported. Names the mirror doesn't have either are remembered for 10 minutes.
- A package is checked against upstream in the background when it is requested again after 5 minutes, and with every mirror sync.
- With **Store archives in Pricore** on, an archive is downloaded on its first install and served from Pricore after that.

On-demand mirrors can be turned off with `MIRROR_ON_DEMAND_ENABLED=false`, for example on a shared installation. See [Configuration](/getting-started/configuration#application).

To route all installs through Pricore, disable Packagist in your project:

```json
{
    "repositories": [
        {"type": "composer", "url": "https://pricore.example.com/acme"},
        {"packagist.org": false}
    ]
}
```

::: warning
Packagist archives are served by GitHub's API, which allows 60 unauthenticated downloads per hour from one IP address. Pricore downloads each archive only once, but a first install of a large project can reach that limit. Turn **Store archives in Pricore** off to let Composer download archives itself.
:::

## Syncing

Every mirror is synced every 4 hours by the scheduler. Open a mirror and click **Sync Now** to sync it immediately, or use the command line:

```bash
php artisan sync:mirror {uuid}
php artisan sync:mirror --organization=acme
php artisan sync:mirror --all
```

A sync adds new versions, updates changed ones and removes versions that are gone upstream. If downloading archives fails, for example because the credentials lack download access, the error is shown in the mirror's **Sync History**.

## Removing a mirror

Open the mirror and choose **Remove Mirror**. The packages it imported stay in your organization but are no longer synced. Check **Also delete its packages** to remove them, with their versions and archives, as well.

## Private networks

Pricore only connects to public IP addresses for mirrors, including for include files, metadata, archives and redirects. If the registry is on a private network, add its exact hostname or IP to `MIRROR_ALLOWED_PRIVATE_HOSTS`:

```bash
MIRROR_ALLOWED_PRIVATE_HOSTS=satis.internal,10.20.30.40
```

The exception only applies to the mirror's own host. The registry can't redirect Pricore, or point archive downloads, to another private address. Credentials are only sent to the mirror's own host as well.

::: warning
Every organization admin can reach every port and path on an allowed host through a mirror. Only allow hosts that serve a Composer registry.
:::

---
description: From an empty machine to installing a private package from your own Composer registry.
---

# Quickstart

Run Pricore on your own machine, connect a Git repository and install a package from it. You need Docker, and a Git repository with a `composer.json` and at least one tag such as `v1.0.0`.

## 1. Start Pricore

In an empty directory:

```bash
curl -o docker-compose.yml https://raw.githubusercontent.com/pricorephp/pricore/main/docker-compose.yml
printf 'REVERB_ECHO_PORT=8080\nREVERB_ECHO_SCHEME=http\n' > .env
docker compose up -d
```

The `.env` file lets your browser receive live updates without a reverse proxy. Skip it when you set up a [production server](/self-hosting/docker).

Once `docker compose ps` shows the `app` container as healthy, create your account and organization:

```bash
docker compose exec app php artisan pricore:install
```

This page assumes you named the organization "Acme", so its slug is `acme`.

## 2. Connect a repository

Sign in at `http://localhost:8000`.

1. Go to **Settings** > **Git Providers** and add a token for GitHub, GitLab or Bitbucket. See [which permissions it needs](/guide/repositories#github-gitlab-and-bitbucket).
2. Open your organization, go to **Repositories** and click **Add Repository**.
3. Choose the provider and the repository.

The first sync starts right away. When it is done, the package is listed under **Packages**.

<Screenshot name="package" alt="A package page with its README, latest version, install command and download count" />

::: tip Webhooks need a public address
Your Git provider can't reach `localhost`, so new pushes don't sync by themselves here. Click **Sync Now** on the repository page instead.
:::

## 3. Create a token

Go to **Organization Settings** > **Access Tokens** and click **Create Token**. Copy the token; it is shown once.

## 4. Install the package

In a PHP project, add your organization as a repository. Composer refuses plain HTTP by default, so allow it for this local test:

```bash
composer config repositories.acme composer http://localhost:8000/acme
composer config secure-http false
composer config --auth http-basic.localhost:8000 token YOUR_TOKEN
composer require acme/billing
```

Replace `acme/billing` with the name of your package. The last command downloads it from Pricore.

::: warning
`composer config --auth` writes the token to `auth.json` in the project. Don't commit that file. Remove `secure-http` from `composer.json` once Pricore runs on HTTPS.
:::

## Next steps

- [Run Pricore in production](/self-hosting/docker), on your own domain with HTTPS.
- [Invite your team](/guide/organizations#members).
- [Install packages in CI](/guide/ci).
- [Serve Packagist through Pricore](/guide/registry-mirrors#mirroring-packagist) as well.

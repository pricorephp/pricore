---
description: Install private packages in CI, publish from a pipeline, and let Dependabot and Renovate read your registry.
---

# CI and update bots

Create an [organization token](/guide/tokens) for each system that installs packages, so you can revoke one without breaking the others. The examples use `pricore.example.com` as the host and `PRICORE_TOKEN` as the name of the secret.

## Installing packages

Composer reads the `COMPOSER_AUTH` environment variable, so nothing has to be written to disk:

::: code-group

```yaml [GitHub Actions]
jobs:
  tests:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
      - run: composer install --no-interaction --prefer-dist
        env:
          COMPOSER_AUTH: '{"http-basic":{"pricore.example.com":{"username":"token","password":"${{ secrets.PRICORE_TOKEN }}"}}}'
```

```yaml [GitLab CI]
tests:
  image: composer:2
  variables:
    COMPOSER_AUTH: '{"http-basic":{"pricore.example.com":{"username":"token","password":"$PRICORE_TOKEN"}}}'
  script:
    - composer install --no-interaction --prefer-dist
```

```yaml [Bitbucket Pipelines]
pipelines:
  default:
    - step:
        image: composer:2
        script:
          - export COMPOSER_AUTH='{"http-basic":{"pricore.example.com":{"username":"token","password":"'"$PRICORE_TOKEN"'"}}}'
          - composer install --no-interaction --prefer-dist
```

```bash [Shell]
export COMPOSER_AUTH='{"http-basic":{"pricore.example.com":{"username":"token","password":"'"$PRICORE_TOKEN"'"}}}'
composer install
```

:::

### In a Docker build

Pass the credentials as a build secret. A build argument or `ENV` would stay readable in the image.

```dockerfile
RUN --mount=type=secret,id=composer_auth \
    COMPOSER_AUTH="$(cat /run/secrets/composer_auth)" composer install --no-dev
```

```bash
docker build --secret id=composer_auth,env=COMPOSER_AUTH .
```

## Publishing a package

Packages in Git don't need this: push a tag and Pricore syncs it. Publish from CI when `composer.json` or the code is generated during a build. The package must be an [uploaded package](/guide/packages#uploading-packages) that already exists in Pricore, and the token needs **Allow publishing packages**.

```yaml
name: Publish
on:
  push:
    tags: ['v*']

jobs:
  publish:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
      - run: composer archive --format=zip --dir=build --file=package
      - run: |
          curl --fail-with-body \
            -H "Authorization: Bearer $PRICORE_PUBLISH_TOKEN" \
            -F archive=@build/package.zip \
            -F version="${GITHUB_REF_NAME#v}" \
            https://pricore.example.com/acme/api/packages/upload
        env:
          PRICORE_PUBLISH_TOKEN: ${{ secrets.PRICORE_PUBLISH_TOKEN }}
```

Running the job again with the same archive succeeds. A different archive for an existing release is refused with `409`. See [Upload a package version](/api/composer#upload-a-package-version).

## Dependabot

Add Pricore as a registry in `.github/dependabot.yml`, and the token as a **Dependabot** secret. Actions secrets aren't available to Dependabot.

```yaml
version: 2
registries:
  pricore:
    type: composer-repository
    url: https://pricore.example.com/acme
    username: token
    password: ${{ secrets.PRICORE_TOKEN }}
updates:
  - package-ecosystem: composer
    directory: /
    registries: [pricore]
    schedule:
      interval: weekly
```

## Renovate

Add a host rule to your Renovate configuration. How you store the secret depends on how you run Renovate; see its [private packages guide](https://docs.renovatebot.com/getting-started/private-packages/).

```json
{
    "hostRules": [
        {
            "hostType": "packagist",
            "matchHost": "pricore.example.com",
            "username": "token",
            "password": "{{ secrets.PRICORE_TOKEN }}"
        }
    ]
}
```

Bots hosted by GitHub or Mend run on the internet, so they can only use a Pricore server they can reach.

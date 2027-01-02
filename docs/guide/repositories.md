---
description: Connect GitHub, GitLab, Bitbucket or any Git server, and keep packages in sync with webhooks.
---

# Repositories

A repository is a Git repository that Pricore reads packages from. Every tag and branch with a `composer.json` becomes a [package version](/guide/packages#versions), and a webhook triggers a new sync when you push.

Adding repositories and everything else on this page requires the Admin or Owner [role](/guide/organizations#roles). Members can see repositories and their sync status.

<Screenshot name="repository" alt="A repository page with its sync status, webhook state, packages and sync history" />

## Providers

| Provider | Authentication | Webhook |
|----------|----------------|---------|
| GitHub | Your GitHub account or a personal access token | Registered automatically |
| GitLab | Your GitLab.com or self-hosted GitLab account | Registered automatically |
| Bitbucket | An Atlassian API token | Registered automatically |
| Generic Git | An [SSH key](/guide/ssh-keys), or none for public repositories | [Set up by hand](#generic-git-webhooks) |

Use Generic Git for anything else that speaks Git, such as Gitea, Forgejo or a plain SSH server.

## Adding a repository

### GitHub, GitLab and Bitbucket

Pricore talks to these providers with your own credentials. Add them once under **Settings** > **Git Providers**:

- **GitHub:** connect your account, or add a personal access token. A classic token needs the `repo` scope; a fine-grained token needs read access to Contents, and read and write access to Webhooks so Pricore can register the webhook.
- **GitLab:** connect your account, or add a token with the `api` scope. For a self-hosted instance, set the **GitLab URL**.
- **Bitbucket:** add your Atlassian email and an API token created at [Atlassian account settings](https://id.atlassian.com/manage-profile/security/api-tokens) with **Create API token with scopes**. Choose Bitbucket and enable `read:user:bitbucket`, `read:repository:bitbucket`, `read:workspace:bitbucket`, `read:webhook:bitbucket` and `write:webhook:bitbucket`.

Then go to **Repositories**, click **Add Repository**, choose the provider and pick the repository. With several accounts for one provider, you also choose which one to use. **Import Repositories** adds several repositories at once.

Pricore keeps syncing with the account the repository was added with, for everyone in the organization. If that person loses access to the repository or removes the credential, syncs start to fail; see [Repository access errors](#repository-access-errors).

### Generic Git

1. For a private repository, [generate an SSH key](/guide/ssh-keys) and add its public key as a deploy key on the Git server.
2. Go to **Repositories**, click **Add Repository** and choose **Generic Git**.
3. Enter the clone URL, for example `git@git.example.com:acme/billing.git`, and select the SSH key. Leave the key empty for a public HTTPS URL.

Use an SSH key instead of putting a username, password or token in the URL. Pricore shows and returns the URL without them.

#### Git servers on a private network

Pricore refuses Generic Git URLs that resolve to a private, loopback or other reserved IP address. This check runs when the repository is added and on every sync, and also applies to redirects.

If your Git server is on a private network, add its hostname or IP, exactly as it appears in the URL, to `GIT_ALLOWED_PRIVATE_HOSTS`:

```bash
GIT_ALLOWED_PRIVATE_HOSTS=git.internal,10.20.30.40
```

::: warning
An allowed host is reachable on every port by every organization admin through the Generic Git provider, and by every user who enters it as a self-hosted GitLab URL. Only allow hosts that serve Git.
:::

## Monorepos

One repository can hold several packages. List their directories under **Package paths**, for example `packages/*`, and Pricore publishes each one. [Monorepos](/guide/monorepos) explains the paths, tag formats and releasing packages separately.

## Syncing

A sync reads the tags and branches, adds and updates versions, removes versions whose tag or branch is gone, and builds [dist archives](/guide/dist-mirroring). It runs:

- when the provider sends a webhook after a push,
- when you click **Sync Now** on the repository page,
- when you run `php artisan sync:repository {uuid}`, or `--organization={slug}` or `--all`.

Pricore doesn't sync on a schedule, so without a working webhook, versions only update when you sync by hand.

The repository page shows the status of the last sync, and **Sync History** lists earlier ones with their counts and errors. With [Reverb](/getting-started/configuration#realtime-updates-reverb) configured, the status updates without reloading the page.

When the provider's rate limit is reached, syncs and webhook registrations of all repositories using the same credential wait until it resets, for up to six hours, and then continue on their own.

### Webhooks

For GitHub, GitLab and Bitbucket, Pricore registers the webhook when you add the repository. If it was deleted or changed on the provider's side, use **Re-register Webhook** on the repository page.

#### Generic Git webhooks

Pricore can't register webhooks on an arbitrary Git server, so you add it yourself:

1. On the repository page, click **Activate Webhook** to get a URL and a secret.
2. Configure your Git server, for example with a Gitea webhook or a `post-receive` hook, to send a `POST` request to the URL after every push.
3. Send the secret as `Authorization: Bearer <secret>`, as an `X-Webhook-Token` header, or as a `?token=` query parameter.

A minimal `post-receive` hook:

```bash
#!/bin/sh
curl -fsS -X POST -H "Authorization: Bearer $PRICORE_WEBHOOK_SECRET" \
  https://pricore.example.com/webhooks/git/{repository-uuid}
```

**Reset Webhook Secret** generates a new secret if the old one leaked.

## Troubleshooting

### Repository access errors

Each sync starts by checking that the credential can read the repository. If it can't, **View error** in the sync history shows what the provider answered. The person who added the repository can fix their credential under **Settings** > **Git Providers**.

| Error | Check |
|-------|-------|
| No token available | That person still has a credential for this provider |
| HTTP 401 | The token hasn't expired or been revoked, and belongs to the right GitLab instance. For a connected account, connect it again. |
| HTTP 403 | The token has the required access, and no IP allowlist or SSO policy blocks it |
| HTTP 404 | The repository path is correct and the account can see it. Providers answer 404 for repositories an account has no access to. On GitLab, at least the Reporter role is needed. |
| Could not connect | The GitLab URL is correct and reachable from Pricore, with a trusted TLS certificate |

For Generic Git, check that the public key is a deploy key on the repository and that the key selected in Pricore still exists.

### A version is missing

- The tag must be a valid version, such as `1.0.0` or `v1.0.0`. Tags like `release-1` are ignored.
- The commit must have a valid `composer.json` (in the package directory, for a monorepo).
- With a [tag format](/guide/monorepos#releasing-packages-separately), check the preview on the **Edit** page.
- For monorepo packages, the version appears once its dist archive is built. Check Horizon for failed jobs.

### Pushes don't trigger a sync

- Pricore must be reachable from the provider at `APP_URL`. A Pricore instance on `localhost` or an internal network won't receive webhooks from GitHub.com.
- Check the delivery log of the webhook at your provider. A `403` response means the secret doesn't match; re-register the webhook or reset the secret.

---
description: Move your organization, packages and proxy setup from Repman to Pricore.
---

# Migrate from Repman

Repman and Pricore are both self-hosted and both use organizations with tokens, so most settings have a direct counterpart. Read [the general order](/migrate/) first.

## What maps to what

| Repman | Pricore |
|--------|---------|
| Organization, with its own subdomain | [Organization](/guide/organizations), with its own path: `pricore.example.com/acme` |
| Packages from GitHub, GitLab, Bitbucket or Git | [Repositories](/guide/repositories) |
| Packagist proxy | [Packagist mirror](/guide/registry-mirrors#mirroring-packagist) |
| Organization tokens | [Organization tokens](/guide/tokens) |
| Security scanner | [Security auditing](/guide/security-auditing) |

## Steps

1. Create the organization in Pricore and add your repositories.
2. If your projects used the Repman proxy plugin, remove it from each project and from your global Composer setup, then use a Packagist mirror in Pricore instead.
3. [Switch your projects](/migrate/#switching-a-project). The repository URL changes from a subdomain to a path. The username stays `token`.
4. Remove the Repman webhooks from your Git provider. Pricore registers its own.

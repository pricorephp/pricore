---
description: See which of your applications have a vulnerable package installed, and the command that fixes it.
---

# Projects

A project is an application that uses your packages, such as a web shop or an internal tool. Pricore reads its `composer.lock` from Git, so it knows exactly which versions are installed. It shows:

- which installed packages are vulnerable, and the command that fixes each one,
- which projects use a package, and which of them are behind.

You don't have to change anything in the application itself: no CI step, plugin or token.

Everyone in the organization can see projects. Adding, changing and deleting them requires the Admin or Owner [role](/guide/organizations#roles).

## Adding projects

1. Go to **Projects** and click **Add Projects**.
2. Choose the provider and select the repositories. For GitHub, GitLab and Bitbucket, Pricore uses the same [Git credentials](/guide/repositories#github-gitlab-and-bitbucket) as for package repositories. For [Generic Git](/guide/repositories#generic-git), enter the clone URL and choose an SSH key.

Pricore reads the lock file right away, registers a webhook and reads it again after every push. It only stores the list of packages from `composer.json` and `composer.lock`, not your code.

A repository that already provides packages can be a project too. The two are separate connections, each with its own webhook.

### Branches

Pricore reads the default branch. If you deploy another branch, enter it under **Settings** on the project page.

### Several applications in one repository

Pricore looks for every `composer.lock` when you add a repository, and makes a project of each, up to 50. It skips `vendor`, `node_modules`, directories with tests or stubs, and directories that start with a dot.

If you add an application later, choose **Find Lock Files** in the settings of one of the projects. This also brings back projects of the same repository that you deleted.

### Generic Git

Pricore can't register a webhook on an arbitrary Git server. The project settings show the URL and secret to [set it up yourself](/guide/repositories#generic-git-webhooks).

## Fixing vulnerabilities

The **Vulnerabilities** tab lists the installed packages that have an advisory, most severe first. Pricore compares what every other package in the lock file requires with the versions that have a fix, and tells you what to do:

| Situation | What you see |
|---|---|
| All requirements allow a fixed version | `composer update vendor/package -W` |
| Only your `composer.json` is in the way | `composer require` with a constraint that allows the fix |
| Other packages are in the way | Which ones, what they require, and a `composer why-not` command to look further |
| There is no fixed version | That there is none, and the suggested replacement if the package is abandoned |

One command at the top updates everything that can be updated now. After you push the new `composer.lock`, the project is checked again.

`-W` also lets Composer update the packages that the vulnerable one depends on, so other packages can change too. Run your tests before you deploy.

::: info
Pricore works this out from the lock file, without running Composer. In some cases Composer decides otherwise, for example because a fixed version needs a newer PHP version.
:::

Packages installed from a branch, such as `dev-main`, can't be compared with advisories. They are listed separately.

New [advisories](/guide/security-auditing#when-scans-run) and [malware](/guide/security-auditing#malware) reports are compared with the stored versions, so a project that nobody works on is checked as well. Turning off scanning for the organization also turns it off for projects.

## Who uses this package?

The **Used by** tab of a package lists the projects that have it installed, with their version, and marks the ones that are behind the latest stable release. When you delete a package or a repository, Pricore names the projects that still use it.

On the **Projects** page you can search by project name, and by installed package:

| Search | Finds projects with |
|---|---|
| `monolog` | any package with "monolog" in its name |
| `monolog/monolog <3.0` | a version of that package below 3.0 |
| `monolog/monolog 2.9.1` | exactly that version |

## Troubleshooting

### No composer.lock found

The file has to be committed on the branch that Pricore reads. Check that it is not in `.gitignore`, and that the branch in the project settings is right. Pricore looks again after every push.

### The lock file can't be read

The project page shows the cause. For access errors, see [Repository access errors](/guide/repositories#repository-access-errors). Pricore keeps showing the packages from the last time it could read the file.

### Changes don't show up

Choose **Read Again** on the project page. If that helps, the webhook isn't working; see [Pushes don't trigger a sync](/guide/repositories#pushes-don-t-trigger-a-sync).

---
title: Install
description: Install Sourdough with composer global require, or scaffold a project without installing it with composer create-project.
---

# Install

<!-- getting-access:start -->
## Getting access

Four things stand between you and the first command. Three are one-time setup; one only matters when you deploy.

1. **The VPN.** Off campus, git.wayne.edu over SSH works only while GlobalProtect (the WSU VPN) is connected. A "connection timed out" on port 22 means the VPN is down.
2. **A git.wayne.edu sign-in.** Either an SSH key added to your git.wayne.edu profile, or HTTPS with Git's credential manager (it asks once, then remembers).
3. **Access to the repos you need.** Every repo under `enterprise-apps` on git.wayne.edu is private, and access is per repo: open the repo's page, click **Request access**, and a maintainer approves it. You get access to the repos you asked for, and only those. A first day needs [Playbook](https://git.wayne.edu/enterprise-apps/playbook), which the app's `composer install` clones, and [images](https://git.wayne.edu/enterprise-apps/images), which `parity image get` pulls Citadel's image from; writing it up adds [PEREGRINE](https://git.wayne.edu/enterprise-apps/peregrine). Without access, git answers "not found".
4. **A Citadel app**, only when you deploy. The Citadel administrators create it.

CAS sign-in needs nothing from you or anyone else: Playbook tells SESAME where WSU's CAS lives, and CAS accepts any wayne.edu address, so a deployed app signs in with no registration. Local work signs in with SESAME's fake driver.

Not live yet: DRAWBRIDGE (the sign-in gateway in front of Citadel apps) and the Entra roles that come with it. Apps sign in with CAS today.
<!-- getting-access:end -->

Sourdough is one PHP command, so it works on Windows, macOS, and Linux.

## Requirements

- PHP 8.3 or newer (`^8.3` in `composer.json`).
- Composer, for the install lines below.
- No PHP extensions are declared in `composer.json`.

Where the code lives: the canonical repository is [enterprise-apps/sourdough](https://git.wayne.edu/enterprise-apps/sourdough) on git.wayne.edu. Open issues and merge requests there; tags are made there, by the maintainer, with an approver. GitHub ([waynestate/sourdough](https://github.com/waynestate/sourdough)) is a read-only push mirror of it: nobody pushes to it, and Packagist reads from it. git.wayne.edu is the starter culture now; GitHub is the slice Packagist eats.

## Install

Two ways in: install the `sourdough` command on your machine, or scaffold without installing.

```bash tab="composer global require"
composer global require waynestate/sourdough
```

```bash tab="composer create-project"
composer create-project waynestate/sourdough
```

> [!NOTE]
> After `composer global require`, the `sourdough` command lives in `composer global config bin-dir --absolute`; put that directory on your PATH.

## Verify

```bash tab="sourdough --version"
sourdough --version
```

Expected:

```
Sourdough 1.2.7
```

The CLI is a Symfony Console application named Sourdough, version 1.2.7 (`bin/sourdough`), so `--version` prints the name and the version.

## Update notice

After a command finishes, Sourdough checks Packagist for a newer stable release of itself and, when there is one, prints one line on stderr:

```
sourdough 0.5.0 is out of date: 0.6.1 is the newest release. Update: composer global update waynestate/sourdough
```

The command at the end depends on how this copy was installed: `git pull` for a source checkout, `composer global update waynestate/sourdough` for a Composer global install (Sourdough ships no PHAR, so a PHAR copy points there too), and `composer update waynestate/sourdough` for a project dependency. When the project's `^` or `~` pin excludes the newest release, the line offers a `composer require waynestate/sourdough:^X.Y` of the newest major.minor instead (`--dev` when the pin sits in `require-dev`). When the newest release has a higher major, the line ends with a link to the [upgrading notes](upgrading.md).

The check reads Packagist at most once a day; the result is cached in the user cache directory (`waynestate/sourdough/update-check.json`). It never writes to stdout and never changes the exit code, and it stays silent under CI, when `WAYNE_NO_UPDATE_CHECK=1` is set, or when the command runs with `--quiet`.

## Next steps

- [Quick start](guides/quick-start.md): bake your first app and run its checks.
- [Pick a shape](guides/shapes.md): choose the permutation your app needs.
- [Commands](reference/commands.md): every flag `sourdough new` accepts.

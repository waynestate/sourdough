---
title: "CI | Sourdough docs"
description: "Set up the generated app's CI with the Preflight components on GitLab and GitHub, and why a git.wayne.edu instance runner is strongly recommended."
url: https://sourdough.apps.wayne.edu/docs/guides/ci.html
llms: https://sourdough.apps.wayne.edu/llms.txt
generator: Squire agent-ready
---

# CI [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#ci)

Sourdough's pipelines run one gate, `composer ci`, on both forges: the same command on GitLab and GitHub. This page covers what each pipeline runs, what green means, and where the pipelines should run. For what the gate contains, continue to [Testing](https://sourdough.apps.wayne.edu/docs/guides/testing.html).

Tip

Strongly recommended: a git.wayne.edu instance runner.

## On GitLab [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#on-gitlab)

Preflight's `php-test` (PHP 8.3, 8.4, 8.5, 8.6) and `composer-audit` components, plus a `composer-ci` job. The raw shapes add the `proctor` component; the Laravel shapes run PROCTOR in a `proctor-root` job (`composer proctor`, which is `proctor check`). On the Laravel shapes, `composer-ci` also runs `composer lint:gitlab` in `after_script`, pass or fail, and keeps Pint's findings as a Code Quality report (`pint-codequality.json`, seven days), so a merge request shows them in its widget. Every shape also includes three gates, `sbom`, `secret-detection` and `a11y`, and ships a `.deploy` template for deploy jobs; they are described below. The Laravel shapes also include `mysql56-migrate`: their tests run on SQLite, which accepts DDL that MySQL 5.6 rejects at deploy, so the job runs `php artisan migrate` against a real MySQL 5.6.51 service instead; the official 5.6 images are amd64 only, so it runs on an `amd64`-tagged runner. Every include is pinned to the Preflight 0.15.0 release commit (`8c31969773afb7666da75e6f5347a153fbe8f666`), with the tag in a trailing comment. The templates keep a schedule as the app's full nightly run: they pin Preflight 0.15.0 but do not take the stack's fast and full tiers (D-176), which are for the stack's own repos.

## One pipeline per push [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#one-pipeline-per-push)

Every shape's pipeline runs branch pipelines only (D-177): a `workflow:` rule skips the merge request pipeline, so an open merge request no longer runs a second pipeline for the same commit, and GitLab's "Pipelines must succeed" check reads the branch pipeline.

`auto_cancel: on_new_commit: interruptible` plus `default: interruptible: true` let a newer push cancel the older pipeline's jobs, and `.deploy` stays `interruptible: false`, so a newer pipeline never cancels a deploy halfway.

Every job still runs on every push: the stack's own fast and full tiers (D-176) lean on a nightly schedule, and a new app may never create one, so apps keep the full suite on every push.

## The accessibility gate [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#the-accessibility-gate)

Every shape's pipeline checks the app's own pages in a real browser (BEST_PRACTICES 6.4). Two jobs share the work, so the checking stays Preflight's:

1. `a11y-pages` boots the app the way its first run on a desk does, with SESAME's fake driver: PHP's built-in server with the local settings from `.env.example` for the raw shapes (the raw app has no dotenv loader, and the pipeline sets no `APP_ENV` of its own, so PROCTOR's `app-env` check stays quiet), `php artisan serve` (after `.env`, a key and an SQLite database) for the Laravel shapes. The shapes with a front end wait for the `frontend` job (`needs: [frontend]`) and serve its build. The job copies `public/`'s static files (never its PHP) into `a11y-site/` and saves each path in `A11Y_PATHS` there as `<path>/index.html`, through one cookie jar, so a page behind sign-in is saved signed in. The server's own origin is cut out of the saved pages, so their links work on any port. `A11Y_DATA` (raw + Vue only: `/api/me`) saves the JSON the page fetches as it loads, so the Vue app draws its signed-in view.
2. Preflight's `a11y` component (`site_dir: a11y-site`, `needs: [a11y-pages]`) opens each page in Chromium with axe-core, light and dark, at 320 and 1280 px, plus the WCAG 1.4.10 reflow check, at WCAG 2.2 AA (WayneUI's floor; the ADA Title II rule names 2.1 AA, which 2.2 AA includes). It blocks: a violation fails the pipeline.

| Shape | `A11Y_PATHS` | What it covers |
| --- | --- | --- |
| Raw PHP | `/` | the one page, signed in by the fake driver |
| Raw PHP + Vue SPA | `/` (and `/api/me` in `A11Y_DATA`) | the Vue app with the signed-in user |
| Laravel + Blade, Blade + Vue islands, Inertia | `/ /dashboard` | the home page signed out, then the dashboard after `/login` signs in |

In production the sign-in page is the CAS server's own, so the part of the sign-in flow an app draws is the signed-in page it lands on. An app owner adds each new page to `A11Y_PATHS` and to the a11y include's `pages` (the two lists name the same pages; `tests/TemplateCiGatesTest.php` holds the templates to that). Every shape renders pages, so every shape gets the gate; an app that later becomes a pure JSON API with no pages can drop the `a11y` include and the `a11y-pages` and `a11y` jobs together.

Note

Automated checks find only part of the problems. axe-core checks a loaded page; it does not follow a client-side navigation, so focus after a route change and announced route changes in the Vue shapes still need a person with a keyboard and a screen reader. The generated README says so.

## The npm install and audit [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#the-npm-install-and-audit)

The shapes with a front end (raw + Vue, Blade + Vue, Inertia) ship a `package-lock.json`, written against the template's `package.json` with npm's one-day release cooldown honored, so a fresh app's first pipeline installs exactly what Sourdough tested (BEST_PRACTICES 4.10). The `frontend` job runs `npm ci --ignore-scripts`, which installs the lock as it is, runs no package's install script, and stops when `package.json` and the lock disagree, then `npm audit --audit-level=high --omit=dev`, which fails the job on a high or critical advisory in a runtime dependency (moderate and low ones are listed, not fatal), then a second `npm audit` that lists every finding, dev tools included, and never fails. The lock is seeded: after the bake it is yours, and npm writes it. Change a dependency with `npm install` and commit `package.json` and `package-lock.json` together. A package that truly needs its install script (a native addon, a binary download) gets an `npm rebuild <name>` line after `npm ci`, by name, so nothing else runs one.

## The seeded composer lock [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#the-seeded-composer-lock)

The raw shapes (raw PHP and raw PHP + Vue) ship a `composer.lock` beside the template's `composer.json`, resolved with real Composer under the template's own three-day release cooldown (`config.policy.cooldown`), so a fresh app's first `composer install` installs exactly what Sourdough tested instead of resolving fresh. A fresh resolve is where the cooldown bites: on the days after a security release every older version of the affected package is advisory-blocked and the fixed one is still in cooldown, so nothing is installable and the app's first install fails. The bake copies the lock into the app, refreshes its `content-hash` against the app's own `composer.json`, and a plain `composer install` then installs from the lock with no resolve. A default bake requires Playbook, which the template's own `composer.json` does not, so each raw shape also ships a `composer.playbook.lock`, the same resolution plus Playbook, and the bake picks the lock the mode needs. The Laravel shapes install from their skeleton's lock and need no seed. When an advisory lands, `scripts/refresh-template-locks.sh` (and its `.ps1` twin) regenerates both locks the same way, exempts only the packages the cooldown still withholds (D-228), audits them, and re-patches the hashes; the schedule-only CI job `refresh-template-locks` runs it and fails with the new locks as artifacts when they differ from the committed ones, so a stale seed is caught here, not on a newcomer's laptop.

## The bill of materials [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#the-bill-of-materials)

Preflight's `sbom` component writes `sbom.cdx.json`, a CycloneDX SBOM of the Composer packages `composer.lock` installs (dev packages left out), and keeps it for 30 days (BEST_PRACTICES 4.15). The shapes with a front end add the npm half in their `frontend` job: `@cyclonedx/cyclonedx-npm`, the CycloneDX project's own tool, pinned to an exact version and run with `--ignore-scripts`, writes `sbom-npm.cdx.json` from what the install put in `node_modules`, dev packages included, because the build tools make the bundle. npm's built-in `npm sbom` refuses a `package.json` without a `version`, which an app's never has. When the next advisory lands, the affected apps are one search per file away. Container image contents are not covered: the shapes build no image in CI.

## Secrets and deploy credentials [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#secrets-and-deploy-credentials)

Preflight's `secret-detection` component runs Gitleaks over the checkout and fails on anything shaped like a credential, redacted in the log and in `gitleaks.json`. A freshly baked app of every shape scans clean.

Citadel deploys an app with a Quick Update, so a baked pipeline holds no deploy credential and runs no deploy job (BEST_PRACTICES 6.5). Each shape ships the part a pipeline file can express, a hidden `.deploy` template for the day an app adds a deploy job:

```yaml
.deploy:
  stage: deploy
  resource_group: deploy
  interruptible: false
  rules:
    - if: $CI_PIPELINE_SOURCE == "merge_request_event"
      when: never
    - if: $CI_COMMIT_REF_PROTECTED == "true"
```

A job that extends it never runs for a merge request and runs only on a protected branch or tag, the only refs where GitLab hands a job its protected variables. One deploy runs at a time, and a newer pipeline never cancels one halfway. `tests/TemplateCiGatesTest.php` fails Sourdough's suite when a shape's job deploys (`stage: deploy` or `environment:`) without extending `.deploy`, when a component input references any variable but the GitLab host and `IMAGE_PREFIX`, or when the file sets a variable named like a credential.

The rest are project settings, so each generated README lists them under "Pipeline": protect `main` and the release tags; keep each deploy credential in a protected, masked (or masked and hidden) variable; never put a credential in the file or a component's inputs; keep the job token allowlist on and add other projects by name; read a fork's merge request before running its pipeline in the project; prefer the deploy target's own secret store for anything long-lived. The pipeline also needs the project to sit in a group that Playbook's job-token allowlist admits (enterprise-apps is, D-169): the file's `COMPOSER_AUTH` variable signs Composer in to git.wayne.edu with the job's own CI token as the password of an http-basic login, so `composer install` can fetch the private Playbook package with no stored secret. All of it works on GitLab Community Edition. Protected environments, which would add an approval step, are a paid tier feature, so the file does not rely on them.

## Is the app still fed? [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#is-the-app-still-fed)

Every shape also ships a `sourdough-feed` job. It installs the newest Sourdough release (`composer create-project waynestate/sourdough`) on the shape's own `composer` image, through `${IMAGE_PREFIX}` and on the `.composer-cache`, and runs two checks against the app's manifest:

- `sourdough manifest --check` lists the managed files edited since the last bake or feed. Drift is normal (feed merges it), so the list is a report and never fails the job.
- `sourdough feed --dry-run` exits `1` when a newer release has template changes the app has not fed. The job exits `1` too, and `allow_failure: exit_codes: [1]` turns that into a warning: a pending feed never blocks a deploy. Its log opens with the `Support:` line, so every pipeline shows the framework's end-of-security date.

Exit `2` from either (no manifest, a manifest from a newer Sourdough, conflict markers left over from the last feed, a bake that failed) fails the job, because the app's record needs fixing before any feed can run. The full table and the job itself are in [Keeping apps current](https://sourdough.apps.wayne.edu/docs/guides/keeping-current.html#feed-in-ci).

An app `sourdough adopt` took in has the job only if its `.gitlab-ci.yml` came from the template: when the app had none, the first feed adds the shape's whole file, job included. When the app keeps a `.gitlab-ci.yml` of its own (`yours` in the manifest), copy the `sourdough-feed` job by hand from a fresh bake of the same shape, with the `.composer-cache` template and the `IMAGE_PREFIX` variable it leans on: see [Your own .gitlab-ci.yml](https://sourdough.apps.wayne.edu/docs/guides/adopt.html#your-own-gitlab-ci-yml). The job's answers mean the same on an adopted app, and `yours` files never turn it yellow.

## Dependency caching [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#dependency-caching)

A pipeline that downloads every image and package on every run can get the runner's address rate limited by Docker Hub, and a busy afternoon of fifty jobs can look like abuse. Every shape's `.gitlab-ci.yml` keeps those downloads cached, so a fed starter does not go asking the neighbors for flour.

**Images.** Each job's image is `${IMAGE_PREFIX}/<image>`, digest pins kept. `IMAGE_PREFIX` defaults to `docker.io`, and a `workflow:` rule sets it to the group's [GitLab Dependency Proxy](https://docs.gitlab.com/user/packages/dependency_proxy/) (`$CI_DEPENDENCY_PROXY_GROUP_IMAGE_PREFIX`) when the GitLab has one. The runner signs in to the proxy on its own; the proxy asks Docker Hub once and serves its copy after that. The Preflight components (0.3.0 and later) put a prefix in front of their own default images themselves, through their `image_prefix` input; every shape hands them `image_prefix: "${IMAGE_PREFIX}"`, so components and jobs follow the same rule. The shapes pass no `image` input, so each component runs the default image its pinned release carries, pinned by digest.

```yaml
workflow:
  auto_cancel:
    on_new_commit: interruptible
  rules:
    - if: $CI_PIPELINE_SOURCE == "merge_request_event"
      when: never
    - if: $CI_DEPENDENCY_PROXY_GROUP_IMAGE_PREFIX
      variables:
        IMAGE_PREFIX: $CI_DEPENDENCY_PROXY_GROUP_IMAGE_PREFIX
    - when: always

default:
  interruptible: true

variables:
  IMAGE_PREFIX: docker.io
```

On a group whose proxy is turned off, set `IMAGE_PREFIX` to `docker.io` in **Settings > CI/CD > Variables**: a project variable beats the file's own.

Warning

To run a component on another image, give its `image` input the plain name, such as `php:8.4-cli-trixie@sha256:<digest>`, never `${IMAGE_PREFIX}/php:...`. The component already adds `image_prefix` in front, so a prefixed image is pulled from a path that does not exist and the job fails before it starts.

**Packages.** `COMPOSER_CACHE_DIR` and `npm_config_cache` point at `.cache/composer/` and `.cache/npm/` inside the project, and every job that installs extends `.composer-cache` (keyed on `composer.lock`) or `.npm-cache` (keyed on `package-lock.json` and `package.json`). A lock change starts a fresh cache, and the install still resolves from the lock, so a cached run never gets a stale package.

The `a11y` component pulls Microsoft's Playwright image from mcr.microsoft.com, which the Dependency Proxy does not front, so it takes no `image_prefix`; the runner's own image cache is what keeps that pull rare.

`tests/TemplateCiCacheTest.php` fails Sourdough's own suite when a shape's own job gains an image without `${IMAGE_PREFIX}/` or an install without its cache, and `tests/PreflightPinTest.php` fails it when a shape pins another Preflight version than the rest, gives a component a prefixed `image`, or leaves out `image_prefix`.

## On GitHub [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#on-github)

`.github/workflows/ci.yml` calls Preflight's reusable workflow with `composer ci`, pinned to Preflight 0.15.0's release commit, the same release as the GitLab pipeline.

## What green means [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#what-green-means)

Green means `composer ci` passed on all four PHP versions on both.

## The smoke jobs on CI [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#the-smoke-jobs-on-ci)

On CI the smoke gate runs as one job per shape: `smoke` (matrix) on GitHub, `smoke-raw`, `smoke-raw-vue`, `smoke-blade`, `smoke-blade-vue` and `smoke-inertia` on GitLab. The GitLab jobs block (since 0.4.0, after every shape baked green there): a red shape fails the pipeline. The GitHub matrix blocks too, since it baked every shape green there. The full recipe is in [Testing](https://sourdough.apps.wayne.edu/docs/guides/testing.html).

The `proof` job runs the whole [proof harness](https://sourdough.apps.wayne.edu/docs/reference/proof.html) on GitLab: every shape and every oven, with the last release fed forward, and keeps the Last run table and every step log as an artifact. It never runs on a push: start it by hand from any pipeline, or from a pipeline schedule that sets `SOURDOUGH_PROOF` to `1`.

## On the bench [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#on-the-bench)

![Five loaves on the proofing bench (raw, raw + vue, blade, blade + islands, inertia) above the feeding schedule chalkboard](https://sourdough.apps.wayne.edu/docs/readme/gallery.jpg)

## The recipe card [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#the-recipe-card)

![Sourdough brand board: the starter jar mark, palette and type](https://sourdough.apps.wayne.edu/docs/readme/board.jpg)

## Related [#](https://sourdough.apps.wayne.edu/docs/guides/ci.html#related)

- [Testing](https://sourdough.apps.wayne.edu/docs/guides/testing.html)
- [Same kitchen, many ovens](https://sourdough.apps.wayne.edu/docs/guides/ovens.html)
- [Wiring the stack in](https://sourdough.apps.wayne.edu/docs/guides/wiring-the-stack.html)
- [Maintaining](https://sourdough.apps.wayne.edu/docs/maintaining.html)

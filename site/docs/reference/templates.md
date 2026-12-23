---
title: "Templates | Sourdough docs"
description: "The templates Sourdough ships, from the raw base to the Laravel overlays, plus the Squire-owned deploy copy at templates/squire/."
url: https://sourdough.apps.wayne.edu/docs/reference/templates.html
llms: https://sourdough.apps.wayne.edu/llms.txt
generator: Squire agent-ready
---

# Templates [#](https://sourdough.apps.wayne.edu/docs/reference/templates.html#templates)

Reference for the template directories under `templates/`: which directory bakes which shape, what each one carries, the Squire-owned deploy copy, and the rules the generator applies before it writes anything. Pick a shape first in [Pick a shape](https://sourdough.apps.wayne.edu/docs/guides/shapes.html), then come back here for the exact values.

Five jars on the shelf, all five full.

![The proof: dough rises past its gold band as WayneUI, SESAME, HELMET, PROCTOR and Preflight go in one by one, over the feeding schedule](https://sourdough.apps.wayne.edu/docs/readme/proof.svg)

## The template directories [#](https://sourdough.apps.wayne.edu/docs/reference/templates.html#the-template-directories)

| Directory | Shape | Status |
| --- | --- | --- |
| `raw/` | Raw PHP with WayneUI's standalone path | generates |
| `raw-vue/` | Raw PHP + Vue SPA over JSON, layered over `raw/` | generates |
| `laravel-blade/` | Laravel + Blade | generates |
| `laravel-blade-vue/` | Laravel + Blade + Vue islands | generates |
| `laravel-inertia/` | Laravel + Inertia/Vue | generates |
| `squire/` | Squire's exported deploy files, not a shape | installed as-is into every app |

The flags that select a shape:

| Flags | Permutation |
| --- | --- |
| (none) or `--raw` | Raw PHP with WayneUI's standalone path |
| `--raw --vue` | Raw PHP + Vue SPA over JSON |
| `--laravel` | Laravel + Blade |
| `--laravel --vue` | Laravel + Blade + Vue islands |
| `--laravel --inertia` (or `--inertia`) | Laravel + Inertia/Vue |

All five permutations bake: raw PHP since 0.1.0, the three Laravel shapes since 0.1.5 and raw PHP + Vue since 0.1.6. `--raw --vue` is the raw PHP bake with a Vue 3 front end over it: PHP answers JSON under `/api/`, Vite builds the Vue app, and `src/Vite.php` loads it from the build or the dev server.

Bake commands for the five shapes:

raw

```bash
sourdough new my-app --raw
```

raw + vue

```bash
sourdough new my-app --raw --vue
```

laravel

```bash
sourdough new my-app --laravel
```

laravel + vue

```bash
sourdough new my-app --laravel --vue
```

inertia

```bash
sourdough new my-app --inertia
```

## What each template carries [#](https://sourdough.apps.wayne.edu/docs/reference/templates.html#what-each-template-carries)

### raw/ [#](https://sourdough.apps.wayne.edu/docs/reference/templates.html#raw)

- Pins WayneUI 2.0.8 (`https://wayneui.apps.wayne.edu/v2/releases/2.0.8/wayne-ui.php`) instead of fetching the floating `main` branch copy.
- Ships Pinstripe's coding standard: `pint.json` (the per preset, with the fetched `public/wayne-ui.php` kept out and `vendor` excluded) and `phpstan.neon` (Pinstripe's raw preset, level 8 over `src/` and `public/`), with `waynestate/pinstripe` in require-dev and the extension-installer plugin allowed.
- Ships `scripts` (`test`, `lint`, `fix`, `analyse`, `proctor`, `ci`) and `scripts-descriptions`, so a generated raw app can run its own gate locally with `composer ci`, which runs test, lint, analyse, proctor and audit in that order. `analyse` runs PHPStan through Pinstripe's `pinstripe-phpstan` wrapper, which drops secret-looking environment variables (tokens, passwords, keys) first, so none of them is written into PHPStan's cache.
- Ships `composer.lock` and `composer.playbook.lock` (seeded: yours after the bake), resolved with real Composer under the template's own three-day release cooldown, so a fresh app's first `composer install` installs from the lock with no fresh resolve; the bake copies the lock the mode needs and refreshes its `content-hash` against the app's `composer.json`.
- Its `.gitlab-ci.yml` runs an explicit `composer-ci` job (`composer install`, then `composer ci`), mirroring the Laravel overlay, so PROCTOR sees a `composer ci` in the pipeline instead of warning that no job runs it.
- `phpunit.xml.dist` fails the run on any PHP or PHPUnit deprecation and names the test that raised it (`failOnDeprecation`, `failOnPhpunitDeprecation`), counting the app's own code (`src/`, `public/`, not the fetched `public/wayne-ui.php`) and skipping indirect deprecations, the ones one package raises because of another.
- Ships `stubs/wayne-ui.php`, a static-analysis stub for the run-time WayneUI functions (`wsu_shell_start`, `wsu_shell_end`) that `phpstan.neon` scans through `scanFiles`, so `composer ci` in a freshly baked raw app no longer fails with function-not-found errors for functions that arrive only with the fetched `public/wayne-ui.php`.
- The front controller answers `404` for any path but `/` (a short not-found page that keeps WayneUI's layout and links home) instead of rendering the home page for every URL; `/up` stays HELMET's and answers first.
- Installs Squire's deploy files from `templates/squire/`: `build.sh`, `deployments/001-first-release.sh`, `scripts/release.sh`, `health.php`, `public/up.php`, and the `.squire/` build context, and records them in `.squire.json` (see the Squire-owned copy, below).
- Ships `public/robots.txt` with `Disallow: /` for every crawler, a written decision PROCTOR's `robots-txt` check accepts; write `Allow: /` instead when the app should be found. The Laravel shapes ship the same file over the skeleton's, which lets every crawler in by default.
- The `a11y-pages` job serves the app with the local settings from `.env.example` (`set -a; . ./.env.example; set +a`), the file Docker and Parity read, so SESAME's fake driver signs in. The pipeline sets no `APP_ENV` of its own, which keeps PROCTOR's `app-env` check quiet.
- Oracle: raw PHP apps run queries through the `App\Oracle` helper, which takes values only as binds and answers mistakes with plain sentences. Its two `oci_*` calls each carry a `// proctor-ignore raw-oci: <reason>` marker, and Squire's `oracle-check.php` is an unchanged Squire kit file, so PROCTOR 1.1 shows all four as allowed INFO lines instead of `raw-oci` warnings. Edit `oracle-check.php` and its calls warn again; any new direct Oracle call in the app warns as usual.

### raw-vue/ [#](https://sourdough.apps.wayne.edu/docs/reference/templates.html#raw-vue)

`sourdough new --raw --vue` copies `raw/` first, then `raw-vue/` over it, so the two raw shapes share the same Squire files, Pinstripe checks, Oracle helper, Playbook and ADVISOR wiring. The manifest records the template as `raw-vue`.

- `public/index.php` boots HELMET, the session and SESAME exactly as `raw/` does. Paths under `/api/` answer JSON: `/api/me` returns the signed-in user (`username` and `name`), an unknown endpoint is a JSON `404`, and a request without a session is a JSON `401` instead of a redirect to CAS. `/` sends the page that loads the Vue app; any other path sends the same page with a `404`, and Vue says the page does not exist.
- `src/Vite.php` prints the stylesheet, `modulepreload` and script tags for `resources/js/app.js` from `public/build/manifest.json` (imported chunks and their CSS included), each with HELMET's CSP nonce. While `npm run dev` runs, `public/hot` holds the dev server's origin and the helper points at it instead, and adds it to the CSP; with `APP_ENV=production` the hot file is ignored. `tests/ViteTest.php` covers both paths.
- `package.json` pins `@waynestate/wayne-ui-css` and `@waynestate/wayne-ui-vue` 2.0.8 exactly, as the Inertia shape does, with Vue 3 and Vite 6. `resources/css/app.css` imports WayneUI's layered `dist/wayne-ui.css`, and `resources/js/App.vue` draws the page with WayneUI's app bar, environment ribbon, cards and footer, served from the app's own origin (no CDN).
- `vite.config.js` builds into `public/build` with the manifest at its top, keeps `public/` (PHP's document root) out of the copy, and writes and removes `public/hot` around the dev server. `.gitignore` adds `/node_modules/`, `/public/build/` and `/public/hot`. The template ships `package-lock.json` (seeded: yours after the bake), so CI and Squire's release script run `npm ci` from it on the first push.
- Drops `stubs/wayne-ui.php` and `phpstan.neon`'s `scanFiles`: Vue draws the chrome, so there is no fetched `public/wayne-ui.php`.
- Its `.gitlab-ci.yml` adds a `frontend` job (`npm ci --ignore-scripts` from the shipped `package-lock.json`, `npm audit --audit-level=high --omit=dev` (runtime dependencies; a second run lists dev-only findings without failing), `npm run build`, and `sbom-npm.cdx.json` from CycloneDX's npm tool) to the raw pipeline, and its `a11y-pages` job waits for that build and also saves `/api/me`, so the accessibility gate sees the Vue app signed in.

### laravel-blade/ [#](https://sourdough.apps.wayne.edu/docs/reference/templates.html#laravel-blade)

- A fresh Laravel skeleton from Composer, the laravel-blade overlay, the stack packages, Squire's laravel deploy files and the manifest.
- Ships `app/Providers/AppServiceProvider.php` with `Schema::defaultStringLength(191)`, so string columns stay inside Citadel's MySQL 5.6 index limit (PROCTOR `mysql56-string-default`).
- The views read the signed-in user as an array (`$user['name']`), because SESAME's `Sesame::user()` returns an array, not an object.
- Deprecations fail the suite: the bake adds `failOnDeprecation`, `failOnPhpunitDeprecation` and the two `displayDetailsOn...` flags to the skeleton's `phpunit.xml` and `ignoreIndirectDeprecations` to its `<source>`, leaving the rest of the file as Laravel wrote it. `tests/TestCase.php` uses `tests/Support/ReportsDeprecationsToPhpUnit.php`, which hands deprecations back to PHPUnit's handler during each test, because Laravel's handler drops them while testing. The other Laravel shapes ship the same.
- `config/helmet.php` holds only the app's own override, `policy_path` (the CREED policy the environment ribbon reads). Every other HELMET setting comes from the package's config, which HELMET's provider merges in, so `composer update` brings new settings and fixes instead of a stale copy hiding them. The other Laravel shapes ship the same file.
- Pinstripe is installed, not copied: `phpstan.neon` includes Pinstripe's Laravel preset (level 8, the ignore hygiene and the banned calls come from the package) and `pint.json` is Pinstripe's `laravel.json` plus three recorded skips for Squire's files (`deploy`, `health.php`, `oracle-check.php`). The app's own `tests/Unit/PinstripeWiringTest.php` holds both files to that, so a new skip needs its reason written down. The `ci` script runs PHPStan through Pinstripe's `pinstripe-phpstan` wrapper, the same as the raw shapes. `composer lint:gitlab` writes Pint's findings as a GitLab Code Quality report (`pint-codequality.json`, ignored by git), and the `composer-ci` job runs it in `after_script`, so the merge request widget shows Pint's findings even when `composer ci` fails. The other Laravel shapes ship the same, as WELD does.
- Next steps: `composer install`, `cp .env.example .env`, `php artisan key:generate`, `php artisan migrate`, `php artisan serve`.

### laravel-blade-vue/ [#](https://sourdough.apps.wayne.edu/docs/reference/templates.html#laravel-blade-vue)

- The Laravel + Blade bake under a front-end layer: Vite with the Vue plugin, a `resources/js/app.js` registry that mounts a Vue 3 app on every `[data-vue-island]` element, and a Counter island live on the dashboard view.
- Ships `tests/Feature/ExampleTest.php` with `$this->withoutVite()`, so `composer ci` in a freshly baked islands app does not fail on the missing Vite manifest before `npm run build` has run.
- Its own `.gitlab-ci.yml`: the Laravel + Blade pipeline plus a `frontend` job (`npm ci --ignore-scripts`, `npm audit --audit-level=high --omit=dev`, `npm run build`, the npm SBOM), whose `public/build/` the `a11y-pages` job serves, because Blade's `@vite` reads the build's manifest.
- Next steps: the Laravel + Blade steps plus `npm install` and `npm run build`.

### laravel-inertia/ [#](https://sourdough.apps.wayne.edu/docs/reference/templates.html#laravel-inertia)

- The same Laravel skeleton, the laravel-inertia overlay (Inertia pages rendered by Vue, Ziggy routes, the stack packages), Squire's laravel deploy files and the manifest.
- Inertia 3 on both sides: `inertiajs/inertia-laravel` `^3.0` and `@inertiajs/vue3` `^3.0`. The root view marks its `<title>` with `data-inertia`, Inertia hands the first page to Vue in a `<script type="application/json">` element (data, not code, so HELMET's CSP has nothing to admit), and no Axios: the pages talk through Inertia's own client. Add `axios` to `package.json` only when your own code imports it. `resources/js/app.ts` hands HELMET's per-request nonce (read from the pre-paint script) to Inertia's `nonce` option, so the progress bar's injected styles pass the CSP.
- Ships `AppServiceProvider` (string length 191 for Citadel's MySQL 5.6) and a `tests/TestCase.php` that writes a stub Vite manifest, so view tests boot without a build.
- The `.gitlab-ci.yml` carries the `ziggy` job: it regenerates `resources/js/ziggy.*` and fails on any diff, so the route list that ships inside the Vite bundle always matches the routes.
- The overlay allows `phpstan/extension-installer`; the appended SESAME and HELMET env keys all ship commented out so package defaults hold instead of being overridden by empty values. `config/sesame.php` defaults `SESAME_FAKE_USERNAME` to `jane.doe`, so the fake driver has a non-empty username.
- Next steps: the Laravel + Blade steps plus `npm install` and `npm run build`.

## Shared wiring in every app [#](https://sourdough.apps.wayne.edu/docs/reference/templates.html#shared-wiring-in-every-app)

| Part | What lands in the app |
| --- | --- |
| Stack packages | HELMET `^1.3`, SESAME `^0.11`, PROCTOR `^1.1`, and in the Laravel shapes CREED `^0.1.8` (PROCTOR's `composer proctor` script is plain `proctor check`: PROCTOR refuses `--policy` in CI since 0.6 and finds CREED's released policy in `vendor/waynestate/creed` by itself; 0.7 adds `proctor gate`, which the Squire kit's release script runs; 0.8 fails a deploy script with Windows line endings; 0.9 fails two paths that differ only by case; 0.10 warns on a secret-looking `VITE_` variable; 0.11 adds `--record`; 0.12 warns when `composer.json` sets no release cooldown and when git does not track `composer.lock`; 0.13 compares the release cooldown with the CREED policy; 0.14 warns when a script in `scripts/` has no `.ps1` or `.sh` twin; 1.0, the first stable line, adds the `deprecations`, `npm-lock-committed` and `image-php` warnings, and a bake that pins it prints no out-of-date notice; 1.1 honors reasoned `proctor-ignore` markers and unchanged Squire kit files, so a bake has no `raw-oci` warning). The raw shapes also require Guzzle and `nyholm/psr7`, the HTTP client and factory the cas driver checks tickets with |
| Playbook | `waynestate/playbook` in `require`, a git repository entry (`type: git`), so Composer clones Playbook with your own git sign-in (Git Credential Manager or a cached HTTPS login) and no token is needed, the seven setting names in `.env.example`, a `composer playbook` script that shows whether Playbook is installed, and a "WSU values (PLAYBOOK)" README section that explains how to get read access |
| ADVISOR | `waynestate/advisor` in `require-dev`, `.mcp.json` git-ignored (a client config starts a program for whoever opens the project), a README "ADVISOR" section; install with `php vendor/bin/advisor install --client=claude --write` |
| Preflight | `.gitlab-ci.yml` pins the Preflight CI components to the 0.15.0 release SHA (`8c31969773afb7666da75e6f5347a153fbe8f666`, with the tag in a trailing comment), which PROCTOR's `preflight-pinned` check accepts on every PROCTOR the shapes allow (0.4 to 0.7 want a 40-hex SHA; 0.8 also takes a release tag). The includes pass no `image` inputs, so each component runs its own default image, pinned by digest inside that release, and the ones that pull from Docker Hub pass `image_prefix: "${IMAGE_PREFIX}"`, so the components and the app's own jobs pull through the same Dependency Proxy rule (`a11y` pulls Playwright's image from Microsoft's registry and takes none) |
| CI gates | every shape's `.gitlab-ci.yml` includes Preflight's `sbom` (Composer SBOM), `secret-detection` (Gitleaks) and `a11y` (axe-core at WCAG 2.2 AA over `a11y-site/`, which the `a11y-pages` job fills by booting the app with SESAME's fake driver and saving each page in `A11Y_PATHS`), and carries a hidden `.deploy` template that runs only on protected refs and never for a merge request; the three Laravel shapes also include `mysql56-migrate`, which runs `php artisan migrate` against a real MySQL 5.6.51 service on an `amd64`-tagged runner, because the tests' SQLite accepts DDL that 5.6 rejects. `tests/TemplateCiGatesTest.php` holds all five shapes to it; see [CI](https://sourdough.apps.wayne.edu/docs/guides/ci.html#the-accessibility-gate) |
| Oracle | wired but dormant: `ORACLE_USERNAME`, `ORACLE_PASSWORD`, and either `ORACLE_TNS` or `ORACLE_HOST`, `ORACLE_PORT`, `ORACLE_SERVICE_NAME` ship commented out in `.env.example`; while they are empty, nothing connects and nothing errors. Laravel apps check the wiring with `php artisan oracle:check` |
| PHP floor | `require.php`, `config.platform.php`, the `.gitlab-ci.yml` test matrix and the README's test-suite line, read from CREED's `policy.json` at bake time (today `^8.3`, `8.3.0`, tested on 8.3, 8.4, 8.5 and 8.6). The templates carry those values as the pinned fallback for a policy that cannot be read. The Docker base and the Sail runtime stay pinned, and a test holds them to a line the matrix tests. See [The PHP floor](https://sourdough.apps.wayne.edu/docs/guides/support.html#the-php-floor) |
| Manifest | `.sourdough/manifest.json`: the Sourdough version, the template, the answers you chose, and a sha256 hash of every file, each marked `managed` or `seeded` |
| Plan | `.sourdough/plan.yaml`: the plan the app was baked from, written after the bake. Not in the manifest, so neither managed nor seeded; feed never touches it. See [The saved plan](https://sourdough.apps.wayne.edu/docs/reference/plan-format.html#the-saved-plan) |

Seeded files are `.env.example` and `README.md`, `package-lock.json` on the shapes with a front end, and `composer.lock` on the raw shapes: Sourdough wrote them once and you own them now. Managed files belong to Sourdough; the manifest is the record `sourdough feed` refreshes, merging in any edits you made. See [The manifest](https://sourdough.apps.wayne.edu/docs/guides/manifest.html).

Note

`--playbook` is kept for compatibility and changes nothing; `--no-playbook` skips the Playbook wiring and is for CI and automated tests only. WSU apps need Playbook. `--no-advisor` skips the ADVISOR wiring.

## The Squire-owned copy (`templates/squire/`) [#](https://sourdough.apps.wayne.edu/docs/reference/templates.html#the-squire-owned-copy-templates-squire)

The deploy files in your app come from Squire's exported copy, checked into this repository at `templates/squire/`: `raw/`, `laravel/`, `static/`, `vue/`, `catalog.json`, `manifest.json`. The copy is Squire 0.13.7's kit: it ships a `.gitattributes` that pins line endings (LF for shell scripts, `.conf` files and Dockerfiles, CRLF for PowerShell), so the deploy layer clears PROCTOR's line-ending warnings; a Laravel release first refuses to run with no `APP_KEY` or with `APP_DEBUG` on in production (and stops on any `APP_ENV` other than production); then its `scripts/release.sh` runs PROCTOR's deploy gate (`proctor gate`) right after `composer audit`, before the frontend build and the migrations, writes the verdict to `storage/squire/proctor-gate.json` (`SQUIRE_PROCTOR_RECORD_DIR`), the baseline the next release is ratcheted against, and after the optimize step restarts Laravel's long-lived processes (`php artisan reload`, or `queue:restart` and `schedule:interrupt` on an older Laravel; report only, `SQUIRE_ARTISAN_RESTART=0` turns it off). The image hardens too: the web's PHP loses its shell functions (`SQUIRE_PHP_DISABLE_FUNCTIONS` sets the list), opcache runs with production settings (`SQUIRE_OPCACHE_VALIDATE`), Apache answers `ServerTokens Prod`, and secrets can be read from `/run/secrets`. Session cookies are `SameSite=Lax` (`.squire/php.ini`), every image the kit builds from is named in full (`docker.io/library/...`) so Buildah and Podman take it, and the portable image ships the built assets without `node_modules/`. Squire owns those files; Sourdough never hand-edits them, installs them as-is and records them in the manifest, so you never edit them by hand.

Every bake also writes `.squire.json`, the record `squire init` keeps in an app: the kit's version, the target (`raw` or `laravel`), the groups installed (`release`, `images`), the PHP line the copy was rendered on and the hash of each kit file it wrote (a file the app already owned, such as the raw shape's `public/index.php`, is not recorded, as Squire records none). With it, `vendor/bin/squire init --check` and `squire update` know the app, and PROCTOR's `script-pair` check reads `scripts/release.sh` as a script that runs on the deploy host, not a developer script missing its `.ps1` twin. Commit it with the rest of the bake.

| Command | What it does |
| --- | --- |
| `composer squire-copy:sync` | rewrites the copy from the installed `waynestate/squire` package (dev dependency `^0.12`) |
| `composer squire-copy:check` | exits 1 when the committed copy has drifted; part of `composer ci` |

When Squire's templates change, regenerate the copy from a Squire checkout, then verify it:

```sh
php ../squire/bin/export-templates.php --to=../sourdough/templates/squire
php ../squire/bin/export-templates.php --to=../sourdough/templates/squire --check
```

Commit the refreshed copy with the Squire commit in the message, and add a CHANGELOG line.

## Rules the generator applies [#](https://sourdough.apps.wayne.edu/docs/reference/templates.html#rules-the-generator-applies)

From the best-practices notes, section 1 (Generating a project):

| Rule | What it requires | Stack today |
| --- | --- | --- |
| Make the permutation an explicit, validated input | take the permutation from flags (`--raw`, `--vue`, `--laravel`, `--inertia`) and refuse combinations that make no sense, such as `--inertia` without `--laravel` | Enforced: `Permutation::fromFlags()` refuses the combinations that make no sense; `tests/PermutationTest.php` covers every valid row and every refused one (`--inertia` alone means `--laravel --inertia`) |
| Offer `--dry-run`, and make it write nothing | print the plan (files, packages, commands) and change nothing on disk | Enforced: `sourdough new --dry-run` prints the plan and writes nothing (`testDryRunWritesNothingAndExitsZero` in `tests/NewCommandTest.php`) |
| Refuse a non-empty target | refuse to generate into a directory that already has files; if overwriting is ever allowed, require a `--force` flag and prompt only when the session is interactive | Enforced: every generator refuses a file or a non-empty directory before writing (`testRefusesNonEmptyTarget`); there is no `--force` |
| Use exit codes that scripts can rely on | 0 on success and distinct non-zero codes for the main failure modes, documented; PROCTOR uses 0 pass, 1 fail, 2 tool error | Checked: 0 done, 1 refused or failed, 2 tool error, the same scheme as PROCTOR (see the commands reference) |
| Keep output friendly to people and to machines | results to stdout and logs, warnings and errors to stderr, `--json` for the plan, color off when output is not a terminal, when `NO_COLOR` is set, or with `--no-color`, prompt only when stdin is a terminal, and `--no-input` so CI and agents never hang | Checked: errors go to stderr, `--json` is tested, `NO_COLOR` wins, `--no-input` is accepted (the CLI never prompts); there is no `--no-color` flag yet |
| Test the generator on every permutation, in temp directories | generate each permutation into a temp directory and compare the result with a stored snapshot; test commands through a tester class rather than a real terminal | Documented; Laravel paths need the network, so their tests run in a pipeline job instead of the unit suite |
| Treat names, paths and templates as untrusted input | check `<dir>` and any app or vendor name against an allow-list before the value reaches a file name, a `composer.json` or a command line; refuse any write whose resolved path falls outside the target directory; keep templates as data: placeholder substitution only, with no code in a template running during generation | Enforced for names: `RawGenerator::assertValidName()` checks every name (letter or number first; then letters, numbers, spaces, dots, dashes and underscores; at most 63 characters) before generation touches the disk, and the test suite generates with hostile names (quotes, backslash, newline, NUL byte, `{{app_slug}}`, path traversal, 64 characters, empty, dashes only, leading dash or dot, a Unicode look-alike), asserting the exception and an absent or empty target dir. Paths stay inside the target by construction: the slug is `[a-z0-9-]` only and every write path is built under the target dir |
| Make the "new app" page and the CLI one engine | the page calls the same plan code as `sourdough new --dry-run --json`, shows the equivalent command, validates on the server with the rules above, and returns the same archive the CLI would write; a snapshot test compares the two | Documented for the page itself; Not yet for the shared-engine rule |

Note

The untrusted-input rule exists because scaffolders have turned template content into code execution before: Backstage's scaffolder let anyone who could edit a registered template run code on the host (CVE-2023-35926, fixed in 1.15.0), and Copier refuses templates that use tasks, migrations or Jinja extensions unless the caller passes `--trust`.

## Related [#](https://sourdough.apps.wayne.edu/docs/reference/templates.html#related)

- [Pick a shape](https://sourdough.apps.wayne.edu/docs/guides/shapes.html)
- [Commands](https://sourdough.apps.wayne.edu/docs/reference/commands.html)
- [Plan format](https://sourdough.apps.wayne.edu/docs/reference/plan-format.html)
- [The manifest](https://sourdough.apps.wayne.edu/docs/guides/manifest.html)
- [Troubleshooting](https://sourdough.apps.wayne.edu/docs/troubleshooting.html)

---
title: "Quick start | Sourdough docs"
description: "Bake your first app with sourdough new, follow its Next steps, and run the app's own checks."
url: https://sourdough.apps.wayne.edu/docs/guides/quick-start.html
llms: https://sourdough.apps.wayne.edu/llms.txt
generator: Squire agent-ready
---

# Quick start [#](https://sourdough.apps.wayne.edu/docs/guides/quick-start.html#quick-start)

From a machine where `sourdough` is installed (see [Install](https://sourdough.apps.wayne.edu/docs/install.html)), bake an app and prove it.

## Steps [#](https://sourdough.apps.wayne.edu/docs/guides/quick-start.html#steps)

1. Scaffold the app.
   ```sh
   sourdough new my-app
   ```
   Expected: exit code `0` (done). The `my-app` directory appears with a Wayne State app in it: SESAME (auth), HELMET (baseline runtime), PROCTOR (checks), and the Preflight CI components already wired in. Sourdough prints Next steps for the new app.
   Not sure which flags you want? The order counter on the [front page](https://sourdough.apps.wayne.edu/#order) writes the command for a shape, an oven and a name, with the same plan and Next steps this command prints. Its "Copy a link to this order" button gives you a link to send a coworker, and the link opens the counter on the same order.
2. Run the app's own checks.
   From inside `my-app/`:
   ```sh
   composer ci
   ```
   Expected: exit code `0`. A freshly baked app passes its own `composer ci` on the first run.

## What you built [#](https://sourdough.apps.wayne.edu/docs/guides/quick-start.html#what-you-built)

- A Wayne State app with the stack already wired in: SESAME (auth), HELMET (baseline runtime), PROCTOR (checks), and the Preflight CI components.
- Playbook wiring by default: a git repository entry (`type: git`), so Composer clones Playbook with your own git sign-in (Git Credential Manager or a cached HTTPS login) and no token is needed, the package in `require`, the seven setting names in `.env.example`, a `composer playbook` script that shows whether Playbook is installed, and a "WSU values (PLAYBOOK)" README section.
- ADVISOR in `require-dev`, a git-ignored `.mcp.json`, and an "ADVISOR" README section.
- Squire's deploy kit, and a "Run it like Citadel" README subsection: the [Parity](https://git.wayne.edu/enterprise-apps/parity) commands that run the app on Citadel's own PHP image, proxy and MySQL 5.6.51. Parity is a separate install; `parity init` (`parity init --mysql` in the Laravel shapes) reads the folder and writes `parity.json`, so Sourdough bakes none.
- `.sourdough/manifest.json`, the starter's memory: the Sourdough version, the template, the answers you chose, and a sha256 hash of every file, each marked `managed` (Sourdough owns it and will update it) or `seeded` (Sourdough wrote it once and you own it now: `.env.example`, `README.md`, `package-lock.json` on the shapes with a front end, and `composer.lock` on the raw shapes).
- `.sourdough/plan.yaml`, the plan the app was baked from: the shape, the name and the stack parts (plus the models and pages, when you baked from a plan file). It bakes the same loaf again with `--plan`; see [The saved plan](https://sourdough.apps.wayne.edu/docs/reference/plan-format.html#the-saved-plan).

Until Citadel publishes the 8.6r1 tar, `parity init` writes the 8.5r3 image into `parity.json`, which is fine for local work (PHP `^8.3`); a deploy runs on 8.6r1. Run `parity image list` to see which images can be downloaded.

## Next steps [#](https://sourdough.apps.wayne.edu/docs/guides/quick-start.html#next-steps)

- Follow the app's printed Next steps: they point at `composer playbook` once dependencies are in, and at `php vendor/bin/advisor install --client=claude --write` for ADVISOR.
- [Pick a shape](https://sourdough.apps.wayne.edu/docs/guides/shapes.html): the permutations, from raw PHP to Laravel plus Inertia/Vue.
- [Describe a plan](https://sourdough.apps.wayne.edu/docs/guides/describe-a-plan.html): describe what the app does and let a model plan it.
- [The manifest](https://sourdough.apps.wayne.edu/docs/guides/manifest.html): what the manifest records, and `sourdough manifest --check`.
- [CI](https://sourdough.apps.wayne.edu/docs/guides/ci.html): set up the generated app's CI; a git.wayne.edu instance runner is strongly recommended.
- [Commands](https://sourdough.apps.wayne.edu/docs/reference/commands.html): every flag and option.

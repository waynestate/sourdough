#!/bin/sh
# Regenerate the raw shapes' seeded composer locks.
#
# templates/raw/composer.lock (and its raw-vue copy) is what a fresh bake
# installs from; composer.playbook.lock beside it is the same resolution
# plus Playbook, which the default bake requires. Run this after an edit to
# templates/raw/composer.json, or when an advisory leaves the committed lock
# stale: it resolves under a valid stand-in name with the template's own
# three-day release cooldown honored, and when the cooldown is the only
# thing standing between the resolution and the fixed release, it takes the
# packages the advisories name out of `composer audit` and updates exactly
# those with --no-cooldown (D-228's one-off bypass, scoped to those names
# instead of the whole command). It never adds anything to an ignore list
# and never changes config.policy: the scratch
# composer.json keeps the template's policy byte for byte, and the bypass
# is one-off, like the command it mirrors. Each lock must pass
# `composer audit --locked` before it is written, and each lock's
# content-hash is patched back at the template's own composer.json. Commit
# the four files it writes.
#
# Needs: composer and php on PATH, this checkout's vendor/ (`composer
# install` first), network to packagist, and git read access to
# git.wayne.edu for the playbook variant (a local mirror works too: set
# PLAYBOOK_REPO to its path). The scheduled CI job refresh-template-locks
# runs it; scripts/refresh-template-locks.ps1 is the Windows twin.
set -eu

repo_root=$(cd "$(dirname "$0")/.." && pwd)
cd "$repo_root"

if [ ! -f vendor/autoload.php ]; then
    echo "FAIL vendor/autoload.php is missing; run 'composer install' in the checkout first." >&2
    exit 1
fi

# Scratch lives under the checkout's .scratch, inside the worktree, and is
# never committed.
scratch=$repo_root/.scratch/refresh-template-locks.$$
trap 'rm -rf "$scratch"' EXIT

plain=$scratch/plain
pb=$scratch/pb
mkdir -p "$plain" "$pb"

# The playbook variant points at git.wayne.edu by default; PLAYBOOK_REPO
# overrides it, for example with a local mirror on a machine that reaches
# the host only through credentials this checkout does not carry.
playbook_repo=${PLAYBOOK_REPO:-https://git.wayne.edu/enterprise-apps/playbook.git}

# The template's own name carries a placeholder Composer refuses to parse,
# so resolve under a valid stand-in; the hash patch below points each lock
# back at the template's real composer.json.
cp templates/raw/composer.json "$plain/composer.json"
php -r '$p = $argv[1]; $c = json_decode((string) file_get_contents($p), true, 512, JSON_THROW_ON_ERROR); $c["name"] = "wsu/template-app"; file_put_contents($p, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");' "$plain/composer.json"

# The playbook variant is the same composer.json plus the Require-mode
# wiring RawGenerator bakes in: the git repository and the package.
cp "$plain/composer.json" "$pb/composer.json"
php -r '
$p = $argv[1];
$repo = $argv[2];
$c = json_decode((string) file_get_contents($p), true, 512, JSON_THROW_ON_ERROR);
$c["repositories"] = [["type" => "git", "url" => $repo]];
$c["require"]["waynestate/playbook"] = "^0.3";
file_put_contents($p, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$pb/composer.json" "$playbook_repo"

# Seed each scratch dir with the lock the variant ships today: if the
# resolve below fails on the cooldown, the audit still has a lock to name
# the advised packages from.
if [ -f templates/raw/composer.lock ]; then
    cp templates/raw/composer.lock "$plain/composer.lock"
fi
if [ -f templates/raw/composer.playbook.lock ]; then
    cp templates/raw/composer.playbook.lock "$pb/composer.lock"
fi

# resolve DIR LABEL: resolve with the template's policy untouched. When
# the release cooldown is what blocks the resolution, take the packages
# the advisories name out of `composer audit` and update exactly those
# with --no-cooldown (D-228's one-off bypass), retrying once with
# --with-dependencies. Any other failure stops the script.
resolve() {
    dir=$1
    label=$2
    if out=$(cd "$dir" && composer update --no-install --no-interaction --no-progress 2>&1); then
        return 0
    fi
    # Only the cooldown may be bypassed, and only for the packages the
    # advisories name. Anything else gets Composer's words and a stop.
    case $out in
        *cooldown*)
            ;;
        *)
            echo "FAIL $label: composer update failed for a reason that is not the release cooldown." >&2
            printf '%s\n' "$out" | tail -n 40 >&2
            return 1
            ;;
    esac

    # The advisory-named packages: audit the lock (the seeded one when the
    # update wrote none) and keep the names this variant requires. An
    # audit exit of 1 is "advisories found", which is what we are here for.
    set +e
    ( cd "$dir" && composer audit --locked --format=json --no-interaction >"$scratch/audit.json" 2>"$scratch/audit.err" )
    audit_rc=$?
    set -e
    if [ "$audit_rc" -gt 1 ]; then
        echo "FAIL $label: composer audit could not read the lock." >&2
        cat "$scratch/audit.err" >&2
        return 1
    fi
    set +e
    names=$(php -r '
    $raw = (string) file_get_contents($argv[1]);
    $start = strpos($raw, "{");
    if (false === $start) {
        fwrite(STDERR, "no JSON in the audit output\n");
        exit(3);
    }
    $decoded = json_decode(substr($raw, $start), true);
    if (!is_array($decoded) || !is_array($decoded["advisories"] ?? null)) {
        fwrite(STDERR, "the audit output carries no advisories section\n");
        exit(3);
    }
    $required = json_decode((string) file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $wanted = array_merge(array_keys($required["require"] ?? []), array_keys($required["require-dev"] ?? []));
    $names = array_values(array_intersect(array_keys($decoded["advisories"]), $wanted));
    sort($names);
    if ([] === $names) {
        exit(4);
    }
    echo implode(" ", $names);
    ' "$scratch/audit.json" "$dir/composer.json")
    names_rc=$?
    set -e
    if [ "$names_rc" -eq 4 ] || [ -z "$names" ]; then
        echo "FAIL $label: the cooldown blocks the resolution, but no advisory names a package this variant requires; wait out the cooldown or edit the template's composer.json." >&2
        return 1
    fi
    if [ "$names_rc" -ne 0 ]; then
        echo "FAIL $label: could not read the advisory names from the audit." >&2
        return 1
    fi

    echo "note $label: the cooldown withholds the fix; updating past it: $names"
    # shellcheck disable=SC2086 # the package names are words on purpose
    if ! out=$(cd "$dir" && composer update $names --no-cooldown --no-install --no-interaction --no-progress 2>&1); then
        echo "note $label: retrying with --with-dependencies"
        # shellcheck disable=SC2086
        if ! out=$(cd "$dir" && composer update $names --no-cooldown --with-dependencies --no-install --no-interaction --no-progress 2>&1); then
            echo "FAIL $label: the targeted --no-cooldown update could not resolve." >&2
            printf '%s\n' "$out" | tail -n 40 >&2
            return 1
        fi
    fi
    return 0
}

resolve "$plain" "the plain lock"
resolve "$pb" "the playbook lock"

# The locks must audit clean before they seed any app.
(cd "$plain" && composer audit --locked --no-interaction)
(cd "$pb" && composer audit --locked --no-interaction)

# Patch each lock's content-hash back at the template's own composer.json
# (placeholder name and all) and write the four committed files. raw-vue
# shares raw's composer.json byte for byte, so it gets the same locks.
php -r '
require $argv[1];
use Waynestate\Sourdough\Generator\GeneratorSupport;
[$templateComposer, $plainLock, $pbLock, $rawDir, $rawVueDir] = array_slice($argv, 2);
foreach ([$plainLock => ["composer.lock"], $pbLock => ["composer.playbook.lock"]] as $src => $names) {
    foreach ([$rawDir, $rawVueDir] as $dir) {
        foreach ($names as $name) {
            $dest = "$dir/$name";
            file_put_contents($dest, (string) file_get_contents($src));
            GeneratorSupport::refreshLockContentHash($dest, $templateComposer);
            $lock = json_decode((string) file_get_contents($dest), true, 512, JSON_THROW_ON_ERROR);
            echo "wrote $dest (", count($lock["packages"]), " + ", count($lock["packages-dev"] ?? []), " dev packages)\n";
        }
    }
}
' vendor/autoload.php templates/raw/composer.json "$plain/composer.lock" "$pb/composer.lock" templates/raw templates/raw-vue

echo "ok refresh-template-locks: commit the four templates/*/composer*.lock files."

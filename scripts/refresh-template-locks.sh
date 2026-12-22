#!/bin/sh
# Regenerate the raw shapes' seeded composer locks.
#
# templates/raw/composer.lock (and its raw-vue copy) is what a fresh bake
# installs from; composer.playbook.lock beside it is the same resolution
# plus Playbook, which the default bake requires. Run this after an edit to
# templates/raw/composer.json, or when an advisory leaves the committed lock
# stale: it resolves under a valid stand-in name with the template's own
# three-day release cooldown honored, exempts only the packages the cooldown
# still withholds (D-228), audits the result, and patches each lock's
# content-hash back at the template's own composer.json. Commit the four
# files it writes.
#
# Needs: composer and php on PATH, this checkout's vendor/ (`composer
# install` first), network to packagist, and anonymous git read access to
# git.wayne.edu for the playbook variant. The scheduled CI job
# refresh-template-locks runs it; scripts/refresh-template-locks.ps1 is the
# Windows twin.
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
$c = json_decode((string) file_get_contents($p), true, 512, JSON_THROW_ON_ERROR);
$c["repositories"] = [["type" => "git", "url" => "https://git.wayne.edu/enterprise-apps/playbook.git"]];
$c["require"]["waynestate/playbook"] = "^0.3";
file_put_contents($p, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$pb/composer.json"

# resolve DIR LABEL: composer update --no-install, cooldown honored. When
# the cooldown still withholds a package, exempt that package from the wait
# (config.policy.cooldown.ignore) and retry: the scratch equivalent of
# D-228's `composer update <names> --no-cooldown`, scoped to the named
# advisory packages instead of the whole command.
resolve() {
    dir=$1
    label=$2
    attempt=0
    while :; do
        attempt=$((attempt + 1))
        if out=$(cd "$dir" && composer update --no-install --no-interaction --no-progress 2>&1); then
            return 0
        fi
        # The package whose versions Composer withheld: the name on the
        # "found NAME[versions] but these were not loaded, because:" line,
        # counted only when one of its reasons is the cooldown itself.
        withheld=$(printf '%s\n' "$out" | awk '
            /but these were not loaded/ {
                line = $0
                sub(/^.*found /, "", line)
                sub(/\[.*/, "", line)
                cur = line
            }
            /still in the cooldown period/ { if (cur != "") print cur }
        ' | sort -u)
        if [ -z "$withheld" ] || [ "$attempt" -ge 8 ]; then
            echo "FAIL $label: composer update failed and there is no new cooldown exemption to add (attempt $attempt)." >&2
            printf '%s\n' "$out" | tail -n 40 >&2
            return 1
        fi
        echo "note $label: the cooldown still withholds $(echo $withheld); exempting them from the wait"
        # shellcheck disable=SC2086 # the package names are words on purpose
        php -r '
        $p = $argv[1];
        $c = json_decode((string) file_get_contents($p), true, 512, JSON_THROW_ON_ERROR);
        $ignore = $c["config"]["policy"]["cooldown"]["ignore"] ?? [];
        foreach (array_slice($argv, 2) as $pkg) {
            if (!in_array($pkg, $ignore, true)) $ignore[] = $pkg;
        }
        $c["config"]["policy"]["cooldown"]["ignore"] = $ignore;
        file_put_contents($p, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        ' "$dir/composer.json" $withheld
    done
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
$exempt = json_decode((string) file_get_contents($argv[7]), true, 512, JSON_THROW_ON_ERROR)["config"]["policy"]["cooldown"]["ignore"];
echo "cooldown exemptions: ", implode(", ", $exempt), "\n";
' vendor/autoload.php templates/raw/composer.json "$plain/composer.lock" "$pb/composer.lock" templates/raw templates/raw-vue "$plain/composer.json"

echo "ok refresh-template-locks: commit the four templates/*/composer*.lock files."

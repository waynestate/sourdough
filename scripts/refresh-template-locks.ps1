# Regenerate the raw shapes' seeded composer locks.
#
# The Windows twin of scripts/refresh-template-locks.sh; read that file for
# what this does and why: one lock per combination a bake can produce
# (Playbook required or not, ADVISOR on or off), resolved under the
# template's own three-day release cooldown, with the one-off D-228 bypass
# for the packages the advisories name when the cooldown is the only thing
# standing between the resolution and the fixed release. Needs PowerShell
# 7, composer and php on PATH, this checkout's vendor/ (`composer install`
# first), network to packagist, and git read access to git.wayne.edu for
# the playbook variants (a local mirror works too: set $env:PLAYBOOK_REPO
# to its path). Commit the eight files it writes.
[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'

$repoRoot = Split-Path -Parent $PSScriptRoot
Set-Location $repoRoot

if (-not (Test-Path 'vendor/autoload.php')) {
    throw 'vendor/autoload.php is missing; run "composer install" in the checkout first.'
}

# Scratch lives under the checkout's .scratch, not in $env:TEMP: a resolved
# lock must come from this tree's templates. .scratch is never committed.
$scratch = Join-Path $repoRoot ".scratch/refresh-template-locks-$PID"
$plain = Join-Path $scratch 'plain'
$pb = Join-Path $scratch 'pb'
$noadv = Join-Path $scratch 'noadv'
$pbnoadv = Join-Path $scratch 'pbnoadv'
New-Item -ItemType Directory -Force -Path $plain, $pb, $noadv, $pbnoadv | Out-Null

try {
    # Run composer in $workdir and return its exit code and combined output.
    function Invoke-Composer {
        param([string]$Workdir, [string[]]$ComposerArgs)
        Push-Location $Workdir
        try {
            $output = & composer @ComposerArgs 2>&1 | Out-String
        }
        finally {
            Pop-Location
        }
        return [pscustomobject]@{ Exit = $LASTEXITCODE; Output = $output }
    }

    # The playbook variants point at git.wayne.edu by default; PLAYBOOK_REPO
    # overrides them, for example with a local mirror on a machine that
    # reaches the host only through credentials this checkout does not carry.
    $playbookRepo = if ($env:PLAYBOOK_REPO) { $env:PLAYBOOK_REPO } else { 'https://git.wayne.edu/enterprise-apps/playbook.git' }

    # The template's own name carries a placeholder Composer refuses to
    # parse, so resolve under a valid stand-in; the hash patch below points
    # each lock back at the template's real composer.json.
    Copy-Item 'templates/raw/composer.json' "$plain/composer.json"
    $c = Get-Content "$plain/composer.json" -Raw | ConvertFrom-Json
    $c.name = 'wsu/template-app'
    $c | ConvertTo-Json -Depth 16 | Set-Content "$plain/composer.json" -NoNewline

    # The playbook variants are the same composer.json plus the Require-mode
    # wiring RawGenerator bakes in: the git repository and the package.
    Copy-Item "$plain/composer.json" "$pb/composer.json"
    $c = Get-Content "$pb/composer.json" -Raw | ConvertFrom-Json
    $c | Add-Member -NotePropertyName repositories -NotePropertyValue @(
        [pscustomobject]@{ type = 'git'; url = $playbookRepo }
    ) -Force
    $c.require | Add-Member -NotePropertyName 'waynestate/playbook' -NotePropertyValue '^0.3' -Force
    $c | ConvertTo-Json -Depth 16 | Set-Content "$pb/composer.json" -NoNewline

    # The no-advisor variants drop ADVISOR from require-dev, the way
    # GeneratorSupport::applyAdvisorComposer does for a --no-advisor bake.
    Copy-Item "$plain/composer.json" "$noadv/composer.json"
    Copy-Item "$pb/composer.json" "$pbnoadv/composer.json"
    foreach ($v in @($noadv, $pbnoadv)) {
        $c = Get-Content "$v/composer.json" -Raw | ConvertFrom-Json
        $c.require-dev | Remove-Member -NotePropertyName 'waynestate/advisor' -Force
        $c | ConvertTo-Json -Depth 16 | Set-Content "$v/composer.json" -NoNewline
    }

    # Seed each scratch dir with the lock the variant ships today: if the
    # resolve below fails on the cooldown, the audit still has a lock to
    # name the advised packages from.
    if (Test-Path 'templates/raw/composer.lock') {
        Copy-Item 'templates/raw/composer.lock' "$plain/composer.lock"
        Copy-Item 'templates/raw/composer.lock' "$noadv/composer.lock"
    }
    if (Test-Path 'templates/raw/composer.playbook.lock') {
        Copy-Item 'templates/raw/composer.playbook.lock' "$pb/composer.lock"
        Copy-Item 'templates/raw/composer.playbook.lock' "$pbnoadv/composer.lock"
    }

    # The advisory-named packages out of an audit's JSON: the names the
    # advisories key on, kept to the ones this variant requires. Exits 4
    # when nothing is named, 3 when the output is not the audit's JSON.
    $advisoryNamesCode = @'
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
'@

    # Resolve $dir with the template's policy untouched. When the release
    # cooldown is what blocks the resolution, take the packages the
    # advisories name out of `composer audit` and update exactly those with
    # --no-cooldown (D-228's one-off bypass), retrying once with
    # --with-dependencies. Any other failure stops the script.
    function Resolve-Locks {
        param([string]$Dir, [string]$Label)
        $r = Invoke-Composer -Workdir $Dir -ComposerArgs @('update', '--no-install', '--no-interaction', '--no-progress')
        if ($r.Exit -eq 0) { return }
        # Only the cooldown may be bypassed, and only for the packages the
        # advisories name. Anything else gets Composer's words and a stop.
        if ($r.Output -notmatch 'cooldown') {
            Write-Host "FAIL $label : composer update failed for a reason that is not the release cooldown."
            ($r.Output -split "\r?\n" | Select-Object -Last 40) | ForEach-Object { Write-Host $_ }
            throw "resolve failed: $label"
        }
        # The advisory-named packages: audit the lock (the seeded one when
        # the update wrote none) and keep the names this variant requires.
        # An audit exit of 1 is "advisories found", which is what we are
        # here for.
        $audit = Invoke-Composer -Workdir $Dir -ComposerArgs @('audit', '--locked', '--format=json', '--no-interaction')
        if ($audit.Exit -gt 1) {
            Write-Host "FAIL $label : composer audit could not read the lock."
            ($audit.Output -split "\r?\n" | Select-Object -Last 40) | ForEach-Object { Write-Host $_ }
            throw "audit failed: $label"
        }
        $auditFile = Join-Path $scratch 'audit.json'
        Set-Content -Path $auditFile -Value $audit.Output -NoNewline
        $names = (& php -r $advisoryNamesCode $auditFile (Join-Path $Dir 'composer.json') 2>&1 | Out-String).Trim()
        $namesExit = $LASTEXITCODE
        if ($namesExit -eq 4 -or -not $names) {
            Write-Host "FAIL $label : the cooldown blocks the resolution, but no advisory names a package this variant requires; wait out the cooldown or edit the template's composer.json."
            throw "resolve failed: $label"
        }
        if ($namesExit -ne 0) {
            Write-Host "FAIL $label : could not read the advisory names from the audit."
            Write-Host $names
            throw "resolve failed: $label"
        }

        Write-Host "note $label : the cooldown withholds the fix; updating past it: $names"
        $targeted = @('update') + @($names -split ' ') + @('--no-cooldown', '--no-install', '--no-interaction', '--no-progress')
        $r = Invoke-Composer -Workdir $Dir -ComposerArgs $targeted
        if ($r.Exit -ne 0) {
            Write-Host "note $label : retrying with --with-dependencies"
            $r = Invoke-Composer -Workdir $Dir -ComposerArgs (@('update') + @($names -split ' ') + @('--no-cooldown', '--with-dependencies', '--no-install', '--no-interaction', '--no-progress'))
            if ($r.Exit -ne 0) {
                Write-Host "FAIL $label : the targeted --no-cooldown update could not resolve."
                ($r.Output -split "\r?\n" | Select-Object -Last 40) | ForEach-Object { Write-Host $_ }
                throw "resolve failed: $label"
            }
        }
    }

    Resolve-Locks -Dir $plain -Label 'the plain lock'
    Resolve-Locks -Dir $pb -Label 'the playbook lock'
    Resolve-Locks -Dir $noadv -Label 'the no-advisor lock'
    Resolve-Locks -Dir $pbnoadv -Label 'the playbook no-advisor lock'

    # The locks must audit clean before they seed any app.
    foreach ($dir in @(@{ Dir = $plain; Label = 'the plain lock' }, @{ Dir = $pb; Label = 'the playbook lock' }, @{ Dir = $noadv; Label = 'the no-advisor lock' }, @{ Dir = $pbnoadv; Label = 'the playbook no-advisor lock' })) {
        $r = Invoke-Composer -Workdir $dir.Dir -ComposerArgs @('audit', '--locked', '--no-interaction')
        if ($r.Exit -ne 0) {
            Write-Host "FAIL $($dir.Label) : composer audit --locked failed."
            ($r.Output -split "\r?\n" | Select-Object -Last 40) | ForEach-Object { Write-Host $_ }
            throw "audit failed: $($dir.Label)"
        }
    }

    # Patch each lock's content-hash back at the template's own composer.json
    # (placeholder name and all) and write the eight committed files.
    # raw-vue shares raw's composer.json byte for byte, so it gets the same
    # locks.
    $phpCode = @'
require $argv[1];
use Waynestate\Sourdough\Generator\GeneratorSupport;
[$templateComposer, $rawDir, $rawVueDir, $plainLock, $pbLock, $noadvLock, $pbNoadvLock] = array_slice($argv, 2);
$map = [
    $plainLock => "composer.lock",
    $pbLock => "composer.playbook.lock",
    $noadvLock => "composer.no-advisor.lock",
    $pbNoadvLock => "composer.playbook.no-advisor.lock",
];
foreach ($map as $src => $name) {
    foreach ([$rawDir, $rawVueDir] as $dir) {
        $dest = "$dir/$name";
        file_put_contents($dest, (string) file_get_contents($src));
        GeneratorSupport::refreshLockContentHash($dest, $templateComposer);
        $lock = json_decode((string) file_get_contents($dest), true, 512, JSON_THROW_ON_ERROR);
        echo "wrote $dest (", count($lock["packages"]), " + ", count($lock["packages-dev"] ?? []), " dev packages)\n";
    }
}
'@
    & php -r $phpCode 'vendor/autoload.php' 'templates/raw/composer.json' 'templates/raw' 'templates/raw-vue' "$plain/composer.lock" "$pb/composer.lock" "$noadv/composer.lock" "$pbnoadv/composer.lock"
    if ($LASTEXITCODE -ne 0) {
        throw 'finalize failed: the locks could not be patched and written'
    }

    Write-Host 'ok refresh-template-locks: commit the eight templates/*/composer*.lock files.'
}
finally {
    Remove-Item -Recurse -Force $scratch -ErrorAction SilentlyContinue
}

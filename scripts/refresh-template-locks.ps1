# Regenerate the raw shapes' seeded composer locks.
#
# The Windows twin of scripts/refresh-template-locks.sh; read that file for
# what this does and why. Needs PowerShell 7, composer and php on PATH, this
# checkout's vendor/ (`composer install` first), network to packagist, and
# anonymous git read access to git.wayne.edu for the playbook variant. Commit
# the four files it writes.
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
New-Item -ItemType Directory -Force -Path $plain, $pb | Out-Null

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

    # The template's own name carries a placeholder Composer refuses to
    # parse, so resolve under a valid stand-in; the hash patch below points
    # each lock back at the template's real composer.json.
    Copy-Item 'templates/raw/composer.json' "$plain/composer.json"
    $c = Get-Content "$plain/composer.json" -Raw | ConvertFrom-Json
    $c.name = 'wsu/template-app'
    $c | ConvertTo-Json -Depth 16 | Set-Content "$plain/composer.json" -NoNewline

    # The playbook variant is the same composer.json plus the Require-mode
    # wiring RawGenerator bakes in: the git repository and the package.
    Copy-Item "$plain/composer.json" "$pb/composer.json"
    $c = Get-Content "$pb/composer.json" -Raw | ConvertFrom-Json
    $c | Add-Member -NotePropertyName repositories -NotePropertyValue @(
        [pscustomobject]@{ type = 'git'; url = 'https://git.wayne.edu/enterprise-apps/playbook.git' }
    ) -Force
    $c.require | Add-Member -NotePropertyName 'waynestate/playbook' -NotePropertyValue '^0.3' -Force
    $c | ConvertTo-Json -Depth 16 | Set-Content "$pb/composer.json" -NoNewline

    # Resolve $dir with the cooldown honored. When the cooldown still
    # withholds a package, exempt that package from the wait
    # (config.policy.cooldown.ignore) and retry: the scratch equivalent of
    # D-228's `composer update <names> --no-cooldown`, scoped to the named
    # advisory packages instead of the whole command.
    function Resolve-Locks {
        param([string]$Dir, [string]$Label)
        $attempt = 0
        while ($true) {
            $attempt++
            $r = Invoke-Composer -Workdir $Dir -ComposerArgs @('update', '--no-install', '--no-interaction', '--no-progress')
            if ($r.Exit -eq 0) { return }
            # The package whose versions Composer withheld: the name on the
            # "found NAME[versions] but these were not loaded, because:"
            # line, counted only when one of its reasons is the cooldown.
            $cur = $null
            $withheld = @()
            foreach ($line in ($r.Output -split "\r?\n")) {
                # Two shapes: the whole reason sits on the "found NAME[...]"
                # line, or an indented reason line follows that line.
                if ($line -match 'still in the cooldown period') {
                    if ($line -match 'found ([a-z0-9._/-]+)\[') { $withheld += $Matches[1] }
                    elseif ($cur) { $withheld += $cur }
                }
                elseif ($line -match 'but these were not loaded') {
                    if ($line -match 'found ([a-z0-9._/-]+)\[') { $cur = $Matches[1] }
                }
            }
            $withheld = @($withheld | Sort-Object -Unique)
            if (-not $withheld -or $attempt -ge 8) {
                Write-Host "FAIL $label : composer update failed and there is no new cooldown exemption to add (attempt $attempt)."
                ($r.Output -split "\r?\n" | Select-Object -Last 40) | ForEach-Object { Write-Host $_ }
                throw "resolve failed: $label"
            }
            Write-Host "note $label : the cooldown still withholds $($withheld -join ' '); exempting them from the wait"
            $p = Join-Path $Dir 'composer.json'
            $c = Get-Content $p -Raw | ConvertFrom-Json
            $ignore = @()
            if ($c.config.policy.cooldown.ignore) { $ignore = @($c.config.policy.cooldown.ignore) }
            foreach ($pkg in $withheld) {
                if ($ignore -notcontains $pkg) { $ignore += $pkg }
            }
            $c.config.policy.cooldown.ignore = $ignore
            $c | ConvertTo-Json -Depth 16 | Set-Content $p -NoNewline
        }
    }

    Resolve-Locks -Dir $plain -Label 'the plain lock'
    Resolve-Locks -Dir $pb -Label 'the playbook lock'

    # The locks must audit clean before they seed any app.
    foreach ($dir in @(@{ Dir = $plain; Label = 'the plain lock' }, @{ Dir = $pb; Label = 'the playbook lock' })) {
        $r = Invoke-Composer -Workdir $dir.Dir -ComposerArgs @('audit', '--locked', '--no-interaction')
        if ($r.Exit -ne 0) {
            Write-Host "FAIL $($dir.Label) : composer audit --locked failed."
            ($r.Output -split "\r?\n" | Select-Object -Last 40) | ForEach-Object { Write-Host $_ }
            throw "audit failed: $($dir.Label)"
        }
    }

    # Patch each lock's content-hash back at the template's own composer.json
    # (placeholder name and all) and write the four committed files. raw-vue
    # shares raw's composer.json byte for byte, so it gets the same locks.
    $phpCode = @'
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
'@
    & php -r $phpCode 'vendor/autoload.php' 'templates/raw/composer.json' "$plain/composer.lock" "$pb/composer.lock" 'templates/raw' 'templates/raw-vue' "$plain/composer.json"
    if ($LASTEXITCODE -ne 0) {
        throw 'finalize failed: the locks could not be patched and written'
    }

    Write-Host 'ok refresh-template-locks: commit the four templates/*/composer*.lock files.'
}
finally {
    Remove-Item -Recurse -Force $scratch -ErrorAction SilentlyContinue
}

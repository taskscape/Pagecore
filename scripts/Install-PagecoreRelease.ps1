[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string] $Archive,
    [Parameter(Mandatory = $true)][string] $SiteRoot,
    # Where the content and uploads seeds go. Defaults to the site root, which
    # is the flat layout the bundled sample uses; a site following the supported
    # production layout passes its private directory instead, so the release
    # never creates data folders under the document root.
    [string] $PrivateRoot
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'ReleaseHelpers.ps1')
$archivePath = (Resolve-Path -LiteralPath $Archive).Path
$sitePath = (Resolve-Path -LiteralPath $SiteRoot).Path
$privatePath = if ($PrivateRoot) { (Resolve-Path -LiteralPath $PrivateRoot).Path } else { $sitePath }
$targetCms = [System.IO.Path]::GetFullPath((Join-Path $sitePath 'cms'))
if (-not $targetCms.StartsWith($sitePath + [System.IO.Path]::DirectorySeparatorChar, [System.StringComparison]::OrdinalIgnoreCase)) {
    throw 'CMS target must be a direct child of the selected site root.'
}
$transactionId = [guid]::NewGuid().ToString('N')
$work = Join-Path $sitePath ".pagecore-install-$transactionId"
$payload = Join-Path $work 'payload'
$backupCms = Join-Path $work 'previous-cms'
$stagedCms = Join-Path $payload 'cms'
$utf8NoBom = New-Object System.Text.UTF8Encoding($false)

# Two local installers for one site cannot reserve or restore the same paths.
$lockKey = if ($env:OS -eq 'Windows_NT') { $sitePath.ToLowerInvariant() } else { $sitePath }
$lockHash = [System.Security.Cryptography.SHA256]::Create()
try { $lockName = [System.BitConverter]::ToString($lockHash.ComputeHash($utf8NoBom.GetBytes($lockKey))).Replace('-', '') }
finally { $lockHash.Dispose() }
$lock = [System.Threading.Mutex]::new($false, "PagecoreInstall-$lockName")
$locked = $false
$keepWork = $false

try {
    try { $locked = $lock.WaitOne(0) } catch [System.Threading.AbandonedMutexException] { $locked = $true }
    if (-not $locked) { throw 'Another Pagecore release install is running for this site.' }
    New-Item -ItemType Directory -Path $work | Out-Null
    [System.IO.File]::WriteAllText((Join-Path $work '.htaccess'), "Require all denied`n", $utf8NoBom)
    Expand-Archive -LiteralPath $archivePath -DestinationPath $payload
    $manifestPath = Join-Path $payload 'manifest.json'
    $manifest = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
    if ($manifest.schema -ne 1 -or -not $manifest.version -or -not $manifest.files) { throw 'Invalid Pagecore release manifest.' }
    $seeds = @()
    $receiptFiles = foreach ($entry in $manifest.files) {
        $relative = [string] $entry.path
        $parts = $relative.Split('/')
        if ($relative -cnotmatch '^(?:VERSION|(?:cms|content|uploads)/.+)$' -or
            $relative.Contains('\') -or $parts -contains '' -or $parts -contains '.' -or $parts -contains '..') {
            throw 'Release manifest contains an unsafe path.'
        }
        $candidate = [System.IO.Path]::GetFullPath((Join-Path $payload $relative))
        if (-not $candidate.StartsWith($payload + [System.IO.Path]::DirectorySeparatorChar, [System.StringComparison]::OrdinalIgnoreCase)) {
            throw 'Release manifest contains an unsafe path.'
        }
        if (-not (Test-Path -LiteralPath $candidate -PathType Leaf)) { throw "Release file missing: $($entry.path)" }
        $actual = Get-PagecoreSha256 -Path $candidate
        if ($actual -ne [string] $entry.sha256) { throw "Release checksum mismatch: $($entry.path)" }

        if ($relative -match '^(content|uploads)/([^/]+)$') {
            $destination = Join-Path $privatePath $relative
            if (Test-Path -LiteralPath $destination -PathType Leaf) {
                # Seeds supply missing defaults. Record the retained site's bytes for drift checks.
                [ordered]@{ path = $relative; sha256 = Get-PagecoreSha256 -Path $destination }
                continue
            }
            $seeds += [pscustomobject]@{ Source = $candidate; Target = $destination }
        }
        $entry
    }

    $configPath = Join-Path $targetCms 'config.php'
    if (Test-Path -LiteralPath $configPath -PathType Leaf) {
        Copy-Item -LiteralPath $configPath -Destination (Join-Path $stagedCms 'config.php') -Force
    }
    $receipt = [ordered]@{
        schema = 1
        version = [string] $manifest.version
        archive_sha256 = Get-PagecoreSha256 -Path $archivePath
        files = @($receiptFiles)
    } | ConvertTo-Json -Depth 6
    $stagedReceipt = Join-Path $work 'receipt.json'
    [System.IO.File]::WriteAllText($stagedReceipt, $receipt, $utf8NoBom)
    $metadata = @(
        [pscustomobject]@{ Source = (Join-Path $payload 'VERSION'); Target = (Join-Path $sitePath 'VERSION'); Backup = (Join-Path $work 'previous-version'); Published = $false }
        [pscustomobject]@{ Source = $stagedReceipt; Target = (Join-Path $sitePath '.pagecore-release.json'); Backup = (Join-Path $work 'previous-receipt.json'); Published = $false }
    )
    $seedFiles = [System.Collections.Generic.List[string]]::new()
    $seedDirectories = [System.Collections.Generic.List[string]]::new()
    $pendingSeeds = [System.Collections.Generic.List[string]]::new()
    $engineInstalled = $false

    try {
        if (Test-Path -LiteralPath $targetCms) { [System.IO.Directory]::Move($targetCms, $backupCms) }
        [System.IO.Directory]::Move($stagedCms, $targetCms)
        $engineInstalled = $true
        foreach ($seed in $seeds) {
            $directory = Split-Path -Parent $seed.Target
            if (-not [System.IO.Directory]::Exists($directory)) {
                [System.IO.Directory]::CreateDirectory($directory) | Out-Null
                $seedDirectories.Add($directory)
            }
            $pending = Join-Path $directory (".pagecore-seed-$transactionId-" + (Split-Path -Leaf $seed.Target))
            $pendingSeeds.Add($pending)
            [System.IO.File]::Copy($seed.Source, $pending)
            [System.IO.File]::Move($pending, $seed.Target)
            $seedFiles.Add($seed.Target)
        }
        foreach ($file in $metadata) {
            try {
                if ([System.IO.File]::Exists($file.Target)) {
                    [System.IO.File]::Replace($file.Source, $file.Target, $file.Backup)
                } else {
                    [System.IO.File]::Move($file.Source, $file.Target)
                }
                $file.Published = $true
            } catch {
                throw "Could not publish release metadata $($file.Target). $($_.Exception.Message)"
            }
        }
    } catch {
        $failure = $_
        $rollbackErrors = @()
        foreach ($file in @($metadata[1], $metadata[0])) {
            try {
                if ([System.IO.File]::Exists($file.Backup)) {
                    if ([System.IO.File]::Exists($file.Target)) {
                        [System.IO.File]::Replace($file.Backup, $file.Target, [NullString]::Value)
                    } else {
                        [System.IO.File]::Move($file.Backup, $file.Target)
                    }
                } elseif ($file.Published) { [System.IO.File]::Delete($file.Target) }
            } catch { $rollbackErrors += $_.Exception.Message }
        }
        foreach ($file in ($seedFiles.ToArray() + $pendingSeeds.ToArray())) {
            try { [System.IO.File]::Delete($file) } catch { $rollbackErrors += $_.Exception.Message }
        }
        foreach ($directory in $seedDirectories) {
            try { [System.IO.Directory]::Delete($directory) } catch { $rollbackErrors += $_.Exception.Message }
        }
        try {
            if ($engineInstalled) { [System.IO.Directory]::Move($targetCms, $stagedCms) }
            if ([System.IO.Directory]::Exists($backupCms)) { [System.IO.Directory]::Move($backupCms, $targetCms) }
        } catch { $rollbackErrors += $_.Exception.Message }
        if ($rollbackErrors) {
            $keepWork = $true
            throw "Release install failed: $($failure.Exception.Message) Rollback incomplete: $($rollbackErrors -join ' | '). Recovery files remain in $work"
        }
        throw
    }
    Write-Host "Installed Pagecore $($manifest.version) into $sitePath"
} finally {
    try {
        if (-not $keepWork -and (Test-Path -LiteralPath $work)) { Remove-Item -LiteralPath $work -Recurse -Force }
    } finally {
        if ($locked) { $lock.ReleaseMutex() }
        $lock.Dispose()
    }
}

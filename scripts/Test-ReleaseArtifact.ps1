[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'ReleaseHelpers.ps1')
Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
$testRoot = Join-Path ([System.IO.Path]::GetTempPath()) ('pagecore-artifact-test-' + [guid]::NewGuid().ToString('N'))
$output = Join-Path $testRoot 'artifacts'
$site = Join-Path $testRoot 'site'

function Get-TestTreeState([string] $root) {
    @(Get-ChildItem -LiteralPath $root -Recurse -Force | Sort-Object FullName | ForEach-Object {
        $relative = $_.FullName.Substring($root.Length + 1)
        if ($_.PSIsContainer) { "$relative/" }
        else { "$relative $(Get-PagecoreSha256 -Path $_.FullName)" }
    }) -join "`n"
}

try {
    New-Item -ItemType Directory -Path (Join-Path $site 'cms') -Force | Out-Null
    [System.IO.File]::WriteAllText((Join-Path $site 'cms\config.php'), '<?php return array();')
    $release = & (Join-Path $PSScriptRoot 'Build-PagecoreRelease.ps1') -OutputDirectory $output
    $checksum = (Get-Content -LiteralPath $release.ChecksumFile -Raw).Trim()
    if ($checksum -ne "$($release.Sha256)  $([System.IO.Path]::GetFileName($release.Archive))") {
        throw 'Release checksum sidecar does not match the built archive.'
    }
    $requiredGuards = @('cms/.htaccess', 'content/.htaccess', 'uploads/.htaccess')
    $zip = [System.IO.Compression.ZipFile]::OpenRead($release.Archive)
    try {
        $reader = [System.IO.StreamReader]::new($zip.GetEntry('manifest.json').Open())
        try { $manifest = $reader.ReadToEnd() | ConvertFrom-Json } finally { $reader.Dispose() }
        $entryNames = @($zip.Entries.FullName)
        if (Compare-Object -ReferenceObject (@($manifest.files.path) + 'manifest.json') -DifferenceObject $entryNames -CaseSensitive) {
            throw 'The ZIP and manifest list different release files.'
        }
        foreach ($guard in $requiredGuards) {
            if ($guard -cnotin $entryNames) { throw "Release archive omitted $guard" }
        }
    } finally { $zip.Dispose() }
    & (Join-Path $PSScriptRoot 'Install-PagecoreRelease.ps1') -Archive $release.Archive -SiteRoot $site
    & (Join-Path $PSScriptRoot 'Test-PagecoreDeployment.ps1') -SiteRoot $site
    if ((Get-Content -LiteralPath (Join-Path $site 'cms\config.php') -Raw) -ne '<?php return array();') {
        throw 'Site-specific configuration was not preserved.'
    }
    foreach ($guard in $requiredGuards) {
        if (-not (Test-Path -LiteralPath (Join-Path $site $guard) -PathType Leaf)) { throw "Install omitted $guard" }
    }

    $siteGuard = Join-Path $site 'content/.htaccess'
    $siteGuardContent = "# Site-specific guard`nRequire all denied`n"
    [System.IO.File]::WriteAllText($siteGuard, $siteGuardContent)
    & (Join-Path $PSScriptRoot 'Install-PagecoreRelease.ps1') -Archive $release.Archive -SiteRoot $site
    & (Join-Path $PSScriptRoot 'Test-PagecoreDeployment.ps1') -SiteRoot $site
    if ([System.IO.File]::ReadAllText($siteGuard) -cne $siteGuardContent) { throw 'Install replaced a site-specific seed guard.' }

    $rollbackSite = Join-Path $testRoot 'rollback-site'
    $rollbackPrivate = Join-Path $testRoot 'rollback-private'
    New-Item -ItemType Directory -Path (Join-Path $rollbackSite 'cms'), (Join-Path $rollbackPrivate 'content') -Force | Out-Null
    [System.IO.File]::WriteAllText((Join-Path $rollbackSite 'cms/engine.php'), '<?php // original engine')
    [System.IO.File]::WriteAllText((Join-Path $rollbackSite 'cms/config.php'), '<?php // original config')
    [System.IO.File]::WriteAllText((Join-Path $rollbackSite 'VERSION'), 'original version')
    [System.IO.File]::WriteAllText((Join-Path $rollbackPrivate 'content/.htaccess'), $siteGuardContent)
    $rollbackReceipt = Join-Path $rollbackSite '.pagecore-release.json'
    $heldReceipt = $null
    if ($env:OS -eq 'Windows_NT') {
        [System.IO.File]::WriteAllText($rollbackReceipt, '{"previous":"receipt"}')
        $heldReceipt = [System.IO.File]::Open($rollbackReceipt, 'Open', 'Read', 'Read')
    } else {
        New-Item -ItemType Directory -Path $rollbackReceipt | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $rollbackReceipt 'previous.json'), '{"previous":"receipt"}')
    }
    try {
        $oldSite = Get-TestTreeState $rollbackSite
        $oldPrivate = Get-TestTreeState $rollbackPrivate
        $lateFailure = $false
        try {
            & (Join-Path $PSScriptRoot 'Install-PagecoreRelease.ps1') -Archive $release.Archive -SiteRoot $rollbackSite -PrivateRoot $rollbackPrivate
        } catch {
            $lateFailure = $_.Exception.Message -like '*Could not publish release metadata*.pagecore-release.json*'
            if (-not $lateFailure) { throw }
        }
        if (-not $lateFailure) { throw 'The late receipt failure was not exercised.' }
        if ((Get-TestTreeState $rollbackSite) -cne $oldSite -or (Get-TestTreeState $rollbackPrivate) -cne $oldPrivate) {
            throw 'An install failure left the existing engine, site data, version or receipt changed.'
        }
    } finally {
        if ($null -ne $heldReceipt) { $heldReceipt.Dispose() }
    }

    foreach ($phase in @('legacy-retired', 'retired', 'activated', 'before-version', 'before-receipt')) {
        $recoverySite = Join-Path $testRoot $phase
        $liveCms = Join-Path $recoverySite 'cms'
        $interrupted = Join-Path $recoverySite ('.pagecore-install-' + [guid]::NewGuid().ToString('N'))
        $interruptedStage = Join-Path $interrupted 'payload/cms'
        $oldConfig = '<?php return array("site_name" => "Original site");'
        New-Item -ItemType Directory -Path $liveCms, $interruptedStage -Force | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $liveCms 'config.php'), $oldConfig)
        [System.IO.File]::WriteAllText((Join-Path $liveCms 'engine.php'), '<?php // previous engine')
        [System.IO.File]::WriteAllText((Join-Path $interruptedStage 'engine.php'), '<?php // uncommitted engine')
        [System.IO.File]::WriteAllText((Join-Path $recoverySite 'VERSION'), 'previous version')
        [System.IO.File]::WriteAllText((Join-Path $recoverySite '.pagecore-release.json'), '{"previous":"receipt"}')
        if ($phase -ne 'legacy-retired') {
            [System.IO.File]::WriteAllText((Join-Path $interrupted 'activation-pending'), 'upgrade')
        }
        [System.IO.Directory]::Move($liveCms, (Join-Path $interrupted 'previous-cms'))
        if ($phase -in @('activated', 'before-version', 'before-receipt')) {
            [System.IO.Directory]::Move($interruptedStage, $liveCms)
        }
        if ($phase -in @('before-version', 'before-receipt')) {
            [System.IO.File]::WriteAllText((Join-Path $interrupted 'metadata-pending'), 'publishing')
            if ($phase -eq 'before-receipt') {
                [System.IO.File]::Move((Join-Path $recoverySite 'VERSION'), (Join-Path $interrupted 'previous-version'))
                [System.IO.File]::WriteAllText((Join-Path $recoverySite 'VERSION'), 'partially published version')
            }
            $priorState = Get-TestTreeState $recoverySite
            $blocked = $false
            try {
                & (Join-Path $PSScriptRoot 'Install-PagecoreRelease.ps1') -Archive $release.Archive -SiteRoot $recoverySite
            } catch {
                $blocked = $_.Exception.Message -like '*interrupted release install needs recovery*' -and $_.Exception.Message.Contains($interrupted)
                if (-not $blocked) { throw }
            }
            if (-not $blocked -or (Get-TestTreeState $recoverySite) -cne $priorState) {
                throw "A retry changed ambiguous interrupted-install state at $phase."
            }
            continue
        }

        & (Join-Path $PSScriptRoot 'Install-PagecoreRelease.ps1') -Archive $release.Archive -SiteRoot $recoverySite
        & (Join-Path $PSScriptRoot 'Test-PagecoreDeployment.ps1') -SiteRoot $recoverySite
        if (Test-Path -LiteralPath $interrupted) { throw "Retry left the prior transaction pending at $phase." }
        if ([System.IO.File]::ReadAllText((Join-Path $liveCms 'config.php')) -cne $oldConfig) {
            throw "Retry lost the previous configuration at $phase."
        }
    }

    Add-Content -LiteralPath (Join-Path $site 'cms\engine.php') -Value '// drift'
    $driftDetected = $false
    try { & (Join-Path $PSScriptRoot 'Test-PagecoreDeployment.ps1') -SiteRoot $site } catch {
        $driftDetected = $_.Exception.Message -like '*Deployment drift detected*'
    }
    if (-not $driftDetected) { throw 'Deployment drift was not detected.' }
    Write-Host "Release artifact $($release.Version) build/install, guard preservation, interrupted-install recovery, rollback and drift checks passed."
} finally {
    if (Test-Path -LiteralPath $testRoot) { Remove-Item -LiteralPath $testRoot -Recurse -Force }
}

$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $false
. (Join-Path $PSScriptRoot 'ReleaseHelpers.ps1')
Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem

$nativeGit = (Get-Command git -CommandType Application | Select-Object -First 1).Source
$temp = (Resolve-Path -LiteralPath ([System.IO.Path]::GetTempPath())).Path.TrimEnd([char[]] '/\')
$fixtureRoot = Join-Path $temp ('pagecore-feed-test-' + [guid]::NewGuid().ToString('N'))
$remote = Join-Path $fixtureRoot 'remote.git'
$writer = Join-Path $fixtureRoot 'writer'
$runner = Join-Path $fixtureRoot 'runner'
$fixture = @{ race = $false; pushes = 0; state = 'absent'; creates = 0; uploads = 0; downloads = 0 }

function Invoke-FixtureGit {
    & $nativeGit @args
    if ($LASTEXITCODE -ne 0) { throw "Git fixture failed: $args" }
}

# Advance the real bare remote just before the publisher pushes its first commit.
function git {
    if ($fixture.race -and $args[2] -eq 'push') {
        $fixture.race = $false
        Invoke-FixtureGit -C $writer push origin main | Out-Host
    }
    if ($args[2] -eq 'push') { $fixture.pushes++ }
    & $nativeGit @args
    $global:LASTEXITCODE = $LASTEXITCODE
}

# Use the CLI argument boundary while exercising local Git and ZIP I/O for real.
function gh {
    if ($args[0] -ne 'release') { throw "Unexpected GitHub CLI call: $args" }
    $global:LASTEXITCODE = 0
    switch ($args[1]) {
        'view' {
            if ($fixture.state -eq 'absent') { $global:LASTEXITCODE = 1; return }
            @{
                isDraft = $fixture.state -eq 'draft'
                publishedAt = if ($fixture.state -eq 'published') { '2026-01-03T00:00:00Z' } else { $null }
                targetCommitish = $fixture.commit
            } | ConvertTo-Json
        }
        'create' {
            if ($fixture.state -ne 'absent' -or $args[-1] -ne $fixture.commit) { throw 'Unexpected release creation.' }
            $fixture.creates++
            $fixture.state = 'draft'
            # Simulate the CLI stopping after creating its draft during the first upload.
            $global:LASTEXITCODE = 1
        }
        'upload' {
            if ($fixture.state -ne 'draft' -or $args[3] -ne $fixture.original.Archive -or $args -notcontains '--clobber') {
                throw 'Expected an upload only to the matching unpublished draft.'
            }
            $fixture.uploads++
        }
        'edit' {
            if ($fixture.state -ne 'draft' -or $fixture.uploads -ne 1 -or $args -notcontains '--draft=false') { throw 'Expected draft completion.' }
            $fixture.state = 'published'
            Invoke-FixtureGit -C $writer tag $args[2] $fixture.commit | Out-Host
            Invoke-FixtureGit -C $writer push origin "refs/tags/$($args[2])" | Out-Host
        }
        'download' {
            if ($fixture.state -ne 'published') { throw 'Attempted to reuse an unpublished archive.' }
            $fixture.downloads++
            $stage = $args[6]
            Copy-Item -LiteralPath $fixture.original.Archive, $fixture.original.ChecksumFile -Destination $stage
        }
        default { throw "Unexpected GitHub release command: $args" }
    }
}

function New-FixtureArchive([string] $directory, [string] $builtAt) {
    New-Item -ItemType Directory -Path $directory | Out-Null
    $archive = Join-Path $directory "pagecore-2.0.0-$($fixture.short).zip"
    $zip = [System.IO.Compression.ZipFile]::Open($archive, [System.IO.Compression.ZipArchiveMode]::Create)
    try {
        $entry = $zip.CreateEntry('cms/build.json')
        $stream = [System.IO.StreamWriter]::new($entry.Open())
        try {
            $stream.Write((@{
                schema = 1; version = '2.0.0'; channel = 'main'; commit = $fixture.commit
                commit_time = '2026-01-01T00:00:00Z'; built_at = $builtAt
            } | ConvertTo-Json))
        } finally { $stream.Dispose() }
    } finally { $zip.Dispose() }
    $sha = Get-PagecoreSha256 -Path $archive
    $checksum = "$archive.sha256"
    [System.IO.File]::WriteAllText($checksum, "$sha  $([System.IO.Path]::GetFileName($archive))`n")
    [pscustomobject]@{
        Version = '2.0.0'; Commit = $fixture.commit; ShortCommit = $fixture.short; CommitTime = '2026-01-01T00:00:00Z'
        Archive = $archive; ArchiveBytes = (Get-Item -LiteralPath $archive).Length; Sha256 = $sha; ChecksumFile = $checksum
    }
}

try {
    New-Item -ItemType Directory -Path $fixtureRoot | Out-Null
    Invoke-FixtureGit init --bare --initial-branch=main $remote
    Invoke-FixtureGit clone $remote $writer
    Invoke-FixtureGit -C $writer config user.name 'Pagecore Fixture'
    Invoke-FixtureGit -C $writer config user.email 'fixture@example.test'
    [System.IO.File]::WriteAllText((Join-Path $writer 'source.txt'), 'original')
    Invoke-FixtureGit -C $writer add -- source.txt
    Invoke-FixtureGit -C $writer commit -m 'First release candidate'
    $fixture.commit = Invoke-FixtureGit -C $writer rev-parse HEAD
    $fixture.short = $fixture.commit.Substring(0, 7)
    Invoke-FixtureGit -C $writer push origin main
    Invoke-FixtureGit clone $remote $runner
    [System.IO.File]::WriteAllText((Join-Path $runner 'source.txt'), 'local working tree change')

    [System.IO.File]::WriteAllText((Join-Path $writer 'source.txt'), 'intervening main change')
    Invoke-FixtureGit -C $writer commit -am 'Advance main during the feed push'
    $intervening = Invoke-FixtureGit -C $writer rev-parse HEAD
    $fixture.original = New-FixtureArchive (Join-Path $fixtureRoot 'original') '2026-01-03T00:00:00Z'
    $fixture.race = $true

    $publishRelease = Join-Path $PSScriptRoot 'Publish-PagecoreRelease.ps1'
    $publishFeed = Join-Path $PSScriptRoot 'Publish-PagecoreFeed.ps1'
    $interrupted = $false
    try { & $publishRelease -Repository 'fixture/pagecore' -Build $fixture.original -RepositoryDirectory $runner }
    catch {
        if ($_.Exception.Message -notlike 'Could not publish release build-*') { throw }
        $interrupted = $true
    }
    if (!$interrupted -or $fixture.state -ne 'draft' -or (Invoke-FixtureGit -C $remote rev-parse main) -ne $fixture.commit) {
        throw 'An interrupted draft upload must leave the feed untouched.'
    }
    & $publishRelease -Repository 'fixture/pagecore' -Build $fixture.original -RepositoryDirectory $runner
    $afterPublish = Invoke-FixtureGit -C $remote rev-parse main
    $parent = Invoke-FixtureGit -C $remote rev-parse 'main^'
    $feed = Invoke-FixtureGit -C $remote show 'main:release/latest.json' | ConvertFrom-Json
    if ($fixture.race -or $fixture.pushes -ne 2 -or $fixture.creates -ne 1 -or $fixture.uploads -ne 1 -or $parent -ne $intervening `
        -or $feed.commit -ne $fixture.commit -or $feed.archive_sha256 -ne $fixture.original.Sha256) {
        throw 'Feed publication did not retry on the advanced tip and preserve the original release identity.'
    }

    $rebuilt = New-FixtureArchive (Join-Path $fixtureRoot 'rebuilt') '2026-01-04T00:00:00Z'
    if ($rebuilt.Sha256 -eq $fixture.original.Sha256) { throw 'The rebuilt archive must contain different bytes.' }
    & $publishRelease -Repository 'fixture/pagecore' -Build $rebuilt -RepositoryDirectory $runner
    if ((Invoke-FixtureGit -C $remote rev-parse main) -ne $afterPublish -or $fixture.creates -ne 1 -or $fixture.downloads -ne 1) {
        throw 'Replaying a published release must use the original archive and leave an identical feed alone.'
    }

    & $publishFeed -RepositoryDirectory $runner -RepositoryUrl 'https://github.com/fixture/pagecore' -Release @{
        version = '2.1.0'; commit = $intervening; commit_time = '2026-01-02T00:00:00Z'; published_at = '2026-01-04T00:00:00Z'
        archive_url = 'https://github.com/fixture/pagecore/releases/download/next/next.zip'
        archive_sha256 = 'a' * 64; archive_bytes = 123
    }
    $newest = Invoke-FixtureGit -C $remote rev-parse main
    & $publishRelease -Repository 'fixture/pagecore' -Build $rebuilt -RepositoryDirectory $runner
    $newestFeed = Invoke-FixtureGit -C $remote show 'main:release/latest.json' | ConvertFrom-Json
    if ((Invoke-FixtureGit -C $remote rev-parse main) -ne $newest -or $newestFeed.commit -ne $intervening `
        -or (Invoke-FixtureGit -C $runner rev-parse HEAD) -ne $fixture.commit `
        -or [System.IO.File]::ReadAllText((Join-Path $runner 'source.txt')) -ne 'local working tree change') {
        throw 'Publication rolled back a newer feed or changed the runner checkout.'
    }
    Write-Host 'PASS: release publication resumes a draft, retries a competing push, reuses the verified archive, and keeps newer feeds.'
} finally {
    if (Test-Path -LiteralPath $fixtureRoot) {
        $resolved = (Resolve-Path -LiteralPath $fixtureRoot).Path
        if ($resolved -ne $fixtureRoot -or (Split-Path -Parent $resolved) -ne $temp) { throw 'Unexpected release fixture path.' }
        Remove-Item -LiteralPath $resolved -Recurse -Force
    }
}

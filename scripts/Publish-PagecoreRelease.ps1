[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string] $Repository,
    [Parameter(Mandatory = $true)][psobject] $Build,
    [string] $RepositoryDirectory = (Join-Path $PSScriptRoot '..')
)

$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $false
. (Join-Path $PSScriptRoot 'ReleaseHelpers.ps1')
$tag = "build-$($Build.ShortCommit)"
$archiveName = [System.IO.Path]::GetFileName($Build.Archive)
$checksumName = [System.IO.Path]::GetFileName($Build.ChecksumFile)
$fields = 'isDraft,publishedAt,targetCommitish'

function Get-ReleaseTagCommit {
    # Prefer the peeled commit when a tag is annotated.
    $tagRef = "refs/tags/$tag"
    $refs = @(& git -C $RepositoryDirectory ls-remote origin $tagRef "$tagRef^{}")
    if ($LASTEXITCODE -ne 0) { throw "Could not inspect remote tag $tag." }
    if ($refs.Count -gt 0) { return ($refs[-1] -split '\s+')[0] }
}

$tagCommit = Get-ReleaseTagCommit
if ($tagCommit -and $tagCommit -cne $Build.Commit) { throw "Tag $tag already references a different commit." }
$published = & gh release view $tag --repo $Repository --json $fields 2>$null
$existing = $LASTEXITCODE -eq 0
if (!$existing) {
    & gh release create $tag $Build.Archive $Build.ChecksumFile --repo $Repository `
        --title "Pagecore $($Build.Version) ($($Build.ShortCommit))" `
        --notes "Automated build of $($Build.Commit)." --target $Build.Commit
    if ($LASTEXITCODE -ne 0) { throw "Could not publish release $tag." }
    $published = & gh release view $tag --repo $Repository --json $fields
    if ($LASTEXITCODE -ne 0) { throw "Could not read the published release $tag." }
}
$published = $published | ConvertFrom-Json
if ($published.isDraft) {
    if (!$tagCommit -and $published.targetCommitish -cne $Build.Commit) { throw "Draft $tag targets a different commit." }
    # Only an unpublished draft for this build can be refreshed after a partial upload.
    & gh release upload $tag $Build.Archive $Build.ChecksumFile --repo $Repository --clobber
    if ($LASTEXITCODE -ne 0) { throw "Could not complete the draft archive for $tag." }
    & gh release edit $tag --repo $Repository --draft=false
    if ($LASTEXITCODE -ne 0) { throw "Could not publish the completed draft $tag." }
    $published = & gh release view $tag --repo $Repository --json $fields
    if ($LASTEXITCODE -ne 0) { throw "Could not read the published release $tag." }
    $published = $published | ConvertFrom-Json
    $existing = $false
}
if ($published.isDraft -or !$published.publishedAt) { throw "Release $tag is unpublished. The update feed was left at the previous build." }

# Check the tag's resolved commit, including the peeled entry of an annotated tag.
if ((Get-ReleaseTagCommit) -cne $Build.Commit) {
    throw "Published tag $tag does not reference $($Build.Commit)."
}

$sha = $Build.Sha256
$bytes = $Build.ArchiveBytes
if ($existing) {
    # A rebuild can have different ZIP timestamps. Advertise the already uploaded bytes.
    Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
    $stage = Join-Path ([System.IO.Path]::GetTempPath()) ('pagecore-published-' + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $stage | Out-Null
    $archive = Join-Path $stage $archiveName
    $checksum = Join-Path $stage $checksumName
    try {
        & gh release download $tag --repo $Repository --dir $stage --pattern $archiveName --pattern $checksumName
        if ($LASTEXITCODE -ne 0) { throw "Could not download the archive and checksum of $tag." }
        $sha = Get-PagecoreSha256 -Path $archive
        $bytes = (Get-Item -LiteralPath $archive).Length
        if ([System.IO.File]::ReadAllText($checksum).Trim() -cne "$sha  $archiveName") {
            throw "The published archive for $tag does not match its checksum."
        }
        $zip = [System.IO.Compression.ZipFile]::OpenRead($archive)
        try {
            $entry = $zip.GetEntry('cms/build.json')
            if ($null -eq $entry) { throw "The published archive for $tag has no build identity." }
            $reader = [System.IO.StreamReader]::new($entry.Open())
            try { $identity = $reader.ReadToEnd() | ConvertFrom-Json } finally { $reader.Dispose() }
            if ($identity.schema -ne 1 -or $identity.commit -cne $Build.Commit -or $identity.version -cne $Build.Version `
                -or $identity.channel -cne 'main' -or [DateTimeOffset] $identity.commit_time -ne [DateTimeOffset] $Build.CommitTime) {
                throw "The published archive for $tag does not match the candidate build identity."
            }
        } finally { $zip.Dispose() }
    } finally {
        [System.IO.File]::Delete($archive)
        [System.IO.File]::Delete($checksum)
        if (![System.IO.Directory]::EnumerateFileSystemEntries($stage).GetEnumerator().MoveNext()) {
            [System.IO.Directory]::Delete($stage)
        }
    }
}

$repositoryUrl = "https://github.com/$Repository"
& (Join-Path $PSScriptRoot 'Publish-PagecoreFeed.ps1') -RepositoryDirectory $RepositoryDirectory -RepositoryUrl $repositoryUrl -Release @{
    version = $Build.Version
    commit = $Build.Commit
    commit_time = $Build.CommitTime
    published_at = ([DateTimeOffset] $published.publishedAt).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ss\Z')
    archive_url = "$repositoryUrl/releases/download/$tag/$archiveName"
    archive_sha256 = $sha
    archive_bytes = $bytes
}

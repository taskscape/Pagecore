[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string] $RepositoryDirectory,
    [Parameter(Mandatory = $true)][string] $RepositoryUrl,
    [Parameter(Mandatory = $true)][hashtable] $Release,
    [ValidateRange(1, 10)][int] $Attempts = 5
)

$ErrorActionPreference = 'Stop'
# Non-fast-forward pushes and ancestry checks have expected nonzero results.
$PSNativeCommandUseErrorActionPreference = $false
$commit = [string] $Release.commit
if ($commit -cnotmatch '^[0-9a-f]{40}$') { throw 'The update feed requires a full release commit.' }
$short = $commit.Substring(0, 7)
$remoteRef = 'refs/heads/main'
$worktree = Join-Path ([System.IO.Path]::GetTempPath()) ('pagecore-feed-' + [guid]::NewGuid().ToString('N'))
$added = $false

try {
    for ($attempt = 1; $attempt -le $Attempts; $attempt++) {
        & git -C $RepositoryDirectory fetch --no-tags origin $remoteRef
        if ($LASTEXITCODE -ne 0) { throw 'Could not fetch the current main branch.' }
        $tip = & git -C $RepositoryDirectory rev-parse --verify FETCH_HEAD
        if ($LASTEXITCODE -ne 0) { throw 'Could not resolve the fetched main branch.' }
        & git -C $RepositoryDirectory merge-base --is-ancestor $commit $tip
        if ($LASTEXITCODE -ne 0) { throw "Release $commit is outside current main history." }

        if ($added) {
            & git -C $worktree switch --detach $tip
        } else {
            & git -C $RepositoryDirectory worktree add --detach $worktree $tip
            $added = $LASTEXITCODE -eq 0
        }
        if ($LASTEXITCODE -ne 0) { throw 'Could not prepare an isolated checkout of main.' }

        $path = Join-Path $worktree 'release/latest.json'
        $previous = if (Test-Path -LiteralPath $path) { Get-Content -LiteralPath $path -Raw | ConvertFrom-Json } else { $null }
        if ($previous) {
            if ($previous.commit -cnotmatch '^[0-9a-f]{40}$') { throw 'The published feed has an invalid commit.' }
            if ($previous.commit -ceq $commit) {
                if ([DateTimeOffset] $previous.commit_time -ne [DateTimeOffset] $Release.commit_time) {
                    throw 'The existing feed disagrees with the verified release on commit_time.'
                }
                foreach ($field in @('version', 'archive_url', 'archive_sha256', 'archive_bytes')) {
                    if ($previous.$field -cne $Release[$field]) { throw "The existing feed disagrees with the verified release on $field." }
                }
                Write-Host "Update feed already advertises $commit."
                return
            }
            & git -C $RepositoryDirectory merge-base --is-ancestor $previous.commit $commit
            if ($LASTEXITCODE -gt 1) { throw 'Could not compare the published and candidate release commits.' }
            if ($LASTEXITCODE -eq 1 -or [version] $previous.version -gt [version] $Release.version `
                -or [DateTimeOffset] $previous.commit_time -ge [DateTimeOffset] $Release.commit_time) {
                Write-Host "Keeping the update feed for $($previous.commit)."
                return
            }
        }

        $feed = [ordered]@{
            schema = 1
            channel = 'main'
            version = $Release.version
            commit = $commit
            commit_time = $Release.commit_time
            published_at = $Release.published_at
            archive_url = $Release.archive_url
            archive_sha256 = $Release.archive_sha256
            archive_bytes = $Release.archive_bytes
            min_php = '8.3.0'
            notes_url = if ($previous) { "$RepositoryUrl/compare/$($previous.commit.Substring(0, 7))...$short" }
                        else { "$RepositoryUrl/commits/main" }
        }
        [System.IO.Directory]::CreateDirectory((Split-Path -Parent $path)) | Out-Null
        [System.IO.File]::WriteAllText($path, (($feed | ConvertTo-Json -Depth 3) + "`n"), [System.Text.UTF8Encoding]::new($false))
        & git -C $worktree add -- release/latest.json
        if ($LASTEXITCODE -ne 0) { throw 'Could not stage the update feed.' }
        & git -C $worktree -c 'user.name=github-actions[bot]' -c 'user.email=41898282+github-actions[bot]@users.noreply.github.com' `
            commit -m "chore(release): publish $($Release.version) ($short) [skip ci]"
        if ($LASTEXITCODE -ne 0) { throw 'Could not commit the update feed.' }
        & git -C $worktree push origin "HEAD:$remoteRef"
        if ($LASTEXITCODE -eq 0) { return }
        Write-Host "Feed push failed on attempt $attempt of $Attempts."
        if ($attempt -lt $Attempts) { Start-Sleep -Seconds $attempt }
    }
    throw "Could not publish the update feed after $Attempts attempts. The published release can be reused on retry."
} finally {
    if ($added) {
        & git -C $RepositoryDirectory worktree remove --force $worktree
        if ($LASTEXITCODE -ne 0) { Write-Warning "Could not remove temporary feed worktree $worktree." }
    }
}

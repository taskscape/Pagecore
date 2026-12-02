#Requires -Version 5.1
<#
.SYNOPSIS
    Sets a new admin password in the Pagecore configuration file.

.DESCRIPTION
    Prompts for a new admin password, generates a secure password hash using
    the local PHP installation, and updates the 'password_hash' entry in the
    configuration file.

    The script looks for PHP in the following order:
    1. The PAGECORE_PHP_EXE environment variable.
    2. C:\Tools\PHP\php.exe
    3. The system PATH.

.NOTES
    The configuration file is located at sample-site/config.php by default.
    A timestamped backup of the configuration file is created before any
    changes are applied.
#>

[CmdletBinding()]
param(
    [string]$ConfigPath = (Join-Path $PSScriptRoot '..\sample-site\config.php')
)

$ErrorActionPreference = 'Stop'

# --- Resolve PHP executable ---
$phpExe = $null
if ($env:PAGECORE_PHP_EXE -and (Test-Path $env:PAGECORE_PHP_EXE)) {
    $phpExe = $env:PAGECORE_PHP_EXE
} elseif (Test-Path 'C:\Tools\PHP\php.exe') {
    $phpExe = 'C:\Tools\PHP\php.exe'
} else {
    $phpExe = (Get-Command 'php.exe' -ErrorAction SilentlyContinue).Source
}

if (-not $phpExe) {
    Write-Error 'PHP executable not found. Please install PHP in C:\Tools\PHP or add it to the system PATH.'
    exit 1
}

# --- Validate configuration file ---
if (-not (Test-Path -LiteralPath $ConfigPath -PathType Leaf)) {
    Write-Error "Configuration file not found at: $ConfigPath"
    exit 1
}

# --- Prompt for new password ---
$securePassword = Read-Host -Prompt 'Enter new admin password' -AsSecureString
$secureConfirm  = Read-Host -Prompt 'Confirm new admin password' -AsSecureString

# Convert SecureStrings to plain text for comparison and hashing
$bstr1 = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($securePassword)
$bstr2 = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($secureConfirm)
$password = [System.Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr1)
$confirm  = [System.Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr2)
[System.Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr1)
[System.Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr2)

if ($password -cne $confirm) {
    Write-Error 'Passwords do not match.'
    exit 1
}

if ($password.Length -lt 8) {
    Write-Error 'Password must be at least 8 characters long.'
    exit 1
}

# Send only ASCII over stdin, including when Windows PowerShell uses ASCII
# for native pipelines. PHP receives the exact UTF-8 bytes entered by the user.
$encodedPassword = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($password))
$hashCommand = @'
$password = base64_decode(trim(stream_get_contents(STDIN)), true);
if ($password === false) { exit(1); }
$hash = password_hash($password, PASSWORD_BCRYPT);
if (!password_verify($password, $hash)) { exit(1); }
echo $hash;
'@
$newHash = $encodedPassword | & $phpExe -r $hashCommand
$password = $confirm = $encodedPassword = $null

if ($LASTEXITCODE -ne 0 -or $newHash -cnotmatch '^\$2y\$\d{2}\$[./A-Za-z0-9]{53}$') {
    Write-Error 'Failed to generate password hash using PHP.'
    exit 1
}

$ConfigPath = (Resolve-Path -LiteralPath $ConfigPath).ProviderPath
$temporary = Join-Path (Split-Path -Parent $ConfigPath) ".pagecore-config-$([Guid]::NewGuid().ToString('N')).php"
$backupPath = "$ConfigPath.bak-$(Get-Date -Format 'yyyyMMdd-HHmmssfff').php"
try {
    $content = [IO.File]::ReadAllText($ConfigPath)
    $pattern = [regex]"('password_hash'\s*=>\s*')[^']*(')"
    if ($pattern.Matches($content).Count -ne 1) {
        throw "Expected one 'password_hash' entry in $ConfigPath."
    }

    $literalHash = [Text.RegularExpressions.MatchEvaluator]{
        param($match)
        $match.Groups[1].Value + $newHash + $match.Groups[2].Value
    }
    $updatedContent = $pattern.Replace($content, $literalHash)
    [IO.File]::WriteAllText($temporary, $updatedContent, (New-Object Text.UTF8Encoding($false)))
    $lint = & $phpExe -l $temporary
    if ($LASTEXITCODE -ne 0) { throw "Generated configuration failed PHP lint. $lint" }
    [IO.File]::Replace($temporary, $ConfigPath, $backupPath)
    Write-Host "Admin password updated successfully in $ConfigPath"
    Write-Host "Backup saved to: $backupPath"
} catch {
    Write-Error "Failed to update configuration: $_"
    exit 1
} finally {
    if ([IO.File]::Exists($temporary)) { [IO.File]::Delete($temporary) }
}

$ErrorActionPreference = 'Stop'
$php = if ($env:PAGECORE_PHP_EXE) { $env:PAGECORE_PHP_EXE } else { 'C:\Tools\PHP\php.exe' }
$fixture = Join-Path ([IO.Path]::GetTempPath()) ('pagecore-password-' + [Guid]::NewGuid().ToString('N'))
[IO.Directory]::CreateDirectory($fixture) | Out-Null
$config = Join-Path $fixture 'config.php'
$original = '<?php return array(''password_hash'' => ''old-hash'', ''site_name'' => ''Fixture'');'
$fixturePassword = 'Fixture$''\path"password' + [char]0x0142

function Read-Host {
    param([string]$Prompt, [switch]$AsSecureString)
    $secure = New-Object System.Security.SecureString
    foreach ($character in $fixturePassword.ToCharArray()) { $secure.AppendChar($character) }
    $secure.MakeReadOnly()
    return $secure
}

try {
    [IO.File]::WriteAllText($config, $original)
    & (Join-Path $PSScriptRoot 'Set-AdminPassword.ps1') -ConfigPath $config
    $bytes = [IO.File]::ReadAllBytes($config)
    if ($bytes[0] -ne 0x3c) { throw 'Generated PHP configuration contains a byte order mark before the opening tag.' }
    $verify = @'
$config = require $argv[1];
$password = base64_decode(trim(stream_get_contents(STDIN)), true);
exit(headers_sent() || $config['site_name'] !== 'Fixture' || !password_verify($password, $config['password_hash']) ? 1 : 0);
'@
    $encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($fixturePassword))
    $encoded | & $php -r $verify -- $config
    if ($LASTEXITCODE -ne 0) { throw 'The updated configuration does not verify the exact test password.' }
    $backups = @(Get-ChildItem -LiteralPath $fixture -Filter 'config.php.bak-*')
    if ($backups.Length -ne 1 -or [IO.File]::ReadAllText($backups[0].FullName) -cne $original) {
        throw 'Password rotation did not retain the old configuration.'
    }

    $invalid = '<?php return array(''password_hash'' => ''old-hash'';'
    [IO.File]::WriteAllText($config, $invalid)
    $failed = $false
    try { & (Join-Path $PSScriptRoot 'Set-AdminPassword.ps1') -ConfigPath $config 2>$null }
    catch { $failed = $true }
    if (-not $failed -and $LASTEXITCODE -eq 0) { throw 'Password rotation reported success for an unparseable configuration.' }
    if ([IO.File]::ReadAllText($config) -cne $invalid) { throw 'Failed rotation modified the original configuration.' }
    if (@(Get-ChildItem -LiteralPath $fixture -Filter '.pagecore-config-*.php').Length -ne 0) { throw 'Failed rotation left a staged configuration.' }
    Write-Host 'PASS: password rotation writes a verified UTF-8 PHP configuration and preserves the original on failure'
} finally {
    Get-ChildItem -LiteralPath $fixture -File | Remove-Item -Force
    Remove-Item -LiteralPath $fixture
}

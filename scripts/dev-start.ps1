param(
    [string]$NodeExe = 'node',
    [string]$PhpExe = 'php',
    [int]$FrontendPort = 5173,
    [int]$HttpPort = 8080,
    [int]$WebSocketPort = 8790,
    [int]$BridgePort = 8791,
    [switch]$ShowAdmin,
    [switch]$CreateInvite
)
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
$directory = Join-Path $repo 'var/frontend-preview'
$credential = Join-Path $directory 'admin.dpapi'
$state = Join-Path $directory 'running.json'
if ($ShowAdmin -or $CreateInvite) {
    if (!(Test-Path -LiteralPath $credential)) { throw 'Initialize the local preview first.' }
    $secret = (Get-Content -Raw -LiteralPath $credential).Trim() | ConvertTo-SecureString
    $admin = [pscredential]::new('metpoker_admin', $secret).GetNetworkCredential()
    if ($ShowAdmin) {
        [pscustomobject]@{ Username = $admin.UserName; Password = $admin.Password }
        return
    }
    if (!(Test-Path -LiteralPath $state)) { throw 'Start the local preview first.' }
    $origin = (Get-Content -Raw -LiteralPath $state | ConvertFrom-Json).origin
    if ($origin -notmatch '^http://127\.0\.0\.1:[0-9]{1,5}$') { throw 'The preview origin is not a local loopback address.' }
    $jar = [Microsoft.PowerShell.Commands.WebRequestSession]::new()
    $api = $origin + '/api/v1'
    $csrf = (Invoke-RestMethod -Uri ($api + '/auth/csrf') -WebSession $jar).data.csrf_token
    function Send-PreviewPost([string]$ApiPath, [hashtable]$Body, [string]$CsrfToken) {
        $headers = @{ Origin = $origin; 'X-CSRF-Token' = $CsrfToken; 'X-Request-ID' = [Guid]::NewGuid().ToString() }
        Invoke-RestMethod -Method Post -Uri ($api + $ApiPath) -WebSession $jar -Headers $headers -ContentType 'application/json' -Body ($Body | ConvertTo-Json -Compress)
    }
    $signed = (Send-PreviewPost '/auth/login' @{ username = $admin.UserName; password = $admin.Password } $csrf).data
    try {
        $invite = (Send-PreviewPost '/admin/invitations' @{} $signed.csrf_token).data
        [pscustomobject]@{ InvitationCode = $invite.invitation_code; ExpiresAt = $invite.expires_at; InvitationId = $invite.id }
    } finally {
        Send-PreviewPost '/auth/logout' @{} $signed.csrf_token | Out-Null
    }
    return
}
$node = (Get-Command $NodeExe -ErrorAction Stop).Source
$php = (Get-Command $PhpExe -ErrorAction Stop).Source
& $node --version
if ($LASTEXITCODE -ne 0) { throw 'Node.js is not available. Supply -NodeExe for an installed version.' }
& $php --version | Select-Object -First 1
if ($LASTEXITCODE -ne 0) { throw 'PHP is not available. Supply -PhpExe for an installed version.' }
if (Test-Path -LiteralPath $state) {
    $running = Get-Content -Raw -LiteralPath $state | ConvertFrom-Json
    try {
        if ((Invoke-WebRequest -Uri ($running.origin + '/api/v1/auth/csrf') -TimeoutSec 2).StatusCode -eq 200) {
            "MetPoker already running at $($running.origin)"
            return
        }
    } catch {}
    throw 'The previous MetPoker preview marker is present but the health check failed.'
}
New-Item -ItemType Directory -Path $directory -Force | Out-Null
if (!(Test-Path -LiteralPath $credential)) {
    $bytes = [byte[]]::new(24)
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    $password = [Convert]::ToBase64String($bytes)
    ConvertTo-SecureString $password -AsPlainText -Force | ConvertFrom-SecureString | Set-Content -LiteralPath $credential
}
$secret = (Get-Content -Raw -LiteralPath $credential).Trim() | ConvertTo-SecureString
$env:METPOKER_DEV_SECRET = [pscredential]::new('metpoker_admin', $secret).GetNetworkCredential().Password
$env:METPOKER_PHP = $php
$env:METPOKER_FRONTEND_PORT = [string]$FrontendPort
$env:METPOKER_HTTP_PORT = [string]$HttpPort
$env:METPOKER_WS_PORT = [string]$WebSocketPort
$env:METPOKER_IPC_PORT = [string]$BridgePort
$stdout = Join-Path $directory 'launcher.log'
$stderr = Join-Path $directory 'launcher-error.log'
try {
    $launcher = Start-Process -FilePath $node -ArgumentList @('scripts/local-stack.mjs','preview') -WorkingDirectory $repo -WindowStyle Hidden -RedirectStandardOutput $stdout -RedirectStandardError $stderr -PassThru
} finally {
    Remove-Item Env:METPOKER_DEV_SECRET -ErrorAction SilentlyContinue
}
for ($attempt = 0; $attempt -lt 100; $attempt++) {
    if (Test-Path -LiteralPath $state) {
        $running = Get-Content -Raw -LiteralPath $state | ConvertFrom-Json
        "MetPoker ready at $($running.origin)"
        return
    }
    if ($launcher.HasExited) { throw ('MetPoker failed to start. See ' + $stderr) }
    Start-Sleep -Milliseconds 200
}
throw 'MetPoker health check is still pending. Review the preview logs.'

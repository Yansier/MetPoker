param([string]$NodeExe = 'node')
$ErrorActionPreference = 'Stop'
$node = (Get-Command $NodeExe -ErrorAction Stop).Source
$repo = Split-Path -Parent $PSScriptRoot
& $node (Join-Path $repo 'scripts/local-stack.mjs') stop
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

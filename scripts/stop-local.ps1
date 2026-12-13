[CmdletBinding()]
param([string] $RuntimeDirectory, [switch] $Database)

$ErrorActionPreference = 'Stop'
if (-not $RuntimeDirectory) {
    $directory = Get-Item -LiteralPath (Join-Path (Split-Path -Parent $PSScriptRoot) '.runtime')
    $RuntimeDirectory = if ($directory.LinkType -eq 'Junction') { $directory.Target } else { $directory.FullName }
}
$runtime = (Get-Item -LiteralPath $RuntimeDirectory).FullName
$record = Join-Path $runtime 'local-processes.json'
$expected = @{ osrm='osrm-routed'; mail='mailpit'; api='php'; queue='php'; scheduler='php'; web='node'; proxy='caddy' }
if (Test-Path -LiteralPath $record) {
    $services = Get-Content -LiteralPath $record -Raw | ConvertFrom-Json
    foreach ($entry in $services.PSObject.Properties) {
        $process = Get-Process -Id $entry.Value -ErrorAction SilentlyContinue
        if ($process -and $expected[$entry.Name] -eq $process.ProcessName) {
            Stop-Process -Id $process.Id
        }
    }
    Remove-Item -LiteralPath $record
}

if ($Database) {
    $data = Join-Path $runtime 'pg-data'
    if (Test-Path -LiteralPath (Join-Path $data 'postmaster.pid')) {
        & (Join-Path $runtime 'pg/pgsql/bin/pg_ctl.exe') -D $data -m fast -w stop
        if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
    }
}

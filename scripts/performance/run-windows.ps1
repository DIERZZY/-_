[CmdletBinding()]
param(
    [Parameter(Mandatory)][string] $RuntimeDirectory,
    [Parameter(Mandatory)][ValidatePattern('^poputi_perf_[a-z0-9_]+$')][string] $Database,
    [Parameter(Mandatory)][string] $K6Path,
    [string] $ProjectDirectory = (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
)

$ErrorActionPreference = 'Stop'
$runtime = (Get-Item -LiteralPath $RuntimeDirectory).FullName
$api = Join-Path (Get-Item -LiteralPath $ProjectDirectory).FullName 'apps/api'
$php = (Get-Command php -ErrorAction Stop).Source
$ext = Join-Path (Split-Path -Parent $php) 'ext'
$router = Join-Path $api 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'
$env:DB_CONNECTION = 'pgsql'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '55432'
$env:DB_DATABASE = $Database
$env:DB_USERNAME = 'poputi'
$env:DB_PASSWORD = [IO.File]::ReadAllText((Join-Path $runtime 'pg-password'))
$env:APP_ENV = 'local'
$env:APP_DEBUG = 'false'
$env:APP_URL = 'http://127.0.0.1:18483'
$env:ROUTER_URL = 'http://127.0.0.1:5000'
$env:POPUTI_API = $env:APP_URL
$env:POPUTI_OSRM = $env:ROUTER_URL
$env:POPUTI_DURATION = '10m'
$env:POPUTI_SUMMARY = (Join-Path $runtime 'performance-results.json') -replace '\\', '/'
$env:XDG_DATA_HOME = Join-Path $runtime 'benchmark-caddy-data'
$env:XDG_CONFIG_HOME = Join-Path $runtime 'benchmark-caddy-config'

$env:PGPASSWORD = $env:DB_PASSWORD
$sql = @'
select f.place_id, t.place_id, to_char(f.planned_at AT TIME ZONE p.timezone, 'YYYY-MM-DD')
from trips x
join trip_stops f on f.trip_id = x.id and f.position = 0
join trip_stops t on t.trip_id = x.id and t.position = 2
join places p on p.id = f.place_id
where x.notes = 'Учебная нагрузка' and x.starts_at > now()
order by x.starts_at, x.id
limit 1;
'@
$queryFile = Join-Path $runtime 'performance-input.sql'
[IO.File]::WriteAllText($queryFile, $sql)
$row = & (Join-Path $runtime 'pg/pgsql/bin/psql.exe') -h $env:DB_HOST -p $env:DB_PORT -U poputi -d $Database -At -f $queryFile
Remove-Item Env:\PGPASSWORD
if ($LASTEXITCODE -ne 0 -or !$row) { throw 'Apply scripts/performance/fixture.sql to a copy of the demo database first.' }
$env:POPUTI_FROM_ID, $env:POPUTI_TO_ID, $env:POPUTI_SEARCH_DATE = $row.Split('|')

Add-Type -Namespace Poputi -Name BenchmarkPower -MemberDefinition @'
[System.Runtime.InteropServices.DllImport("kernel32.dll")]
public static extern uint SetThreadExecutionState(uint flags);
'@

$workers = @()
$ports = 18484..18487
$config = Join-Path $runtime 'Caddyfile.performance'
@('{','    admin off','    auto_https off','}',
  'http://127.0.0.1:18483 {','    reverse_proxy {',
  ('        to ' + (($ports | ForEach-Object { "127.0.0.1:$_" }) -join ' ')),
  '        lb_policy least_conn','    }','}') | Set-Content -LiteralPath $config -Encoding ascii

try {
    # Keep Windows awake for the run without changing its power profile.
    [Poputi.BenchmarkPower]::SetThreadExecutionState([uint32]2147483649) | Out-Null
    foreach ($port in $ports) {
        $arguments = @('-n','-d',('extension_dir="' + $ext + '"'),'-d','extension=openssl','-d','extension=curl',
            '-d','extension=pdo_pgsql','-d','extension=mbstring','-d','opcache.enable_cli=1',
            '-S',"127.0.0.1:$port",'-t','.',('"' + $router + '"'))
        $workers += Start-Process -FilePath $php -ArgumentList $arguments -WorkingDirectory (Join-Path $api 'public') -WindowStyle Hidden -PassThru `
            -RedirectStandardOutput (Join-Path $runtime "benchmark-$port.out.log") -RedirectStandardError (Join-Path $runtime "benchmark-$port.err.log")
    }
    $workers += Start-Process -FilePath (Join-Path $runtime 'caddy/caddy.exe') -ArgumentList @('run','--config',('"' + $config + '"'),'--adapter','caddyfile') -WindowStyle Hidden -PassThru `
        -RedirectStandardOutput (Join-Path $runtime 'benchmark-caddy.out.log') -RedirectStandardError (Join-Path $runtime 'benchmark-caddy.err.log')
    foreach ($port in ($ports + 18483)) {
        $address = "http://127.0.0.1:$port"
        $healthy = $false
        for ($i = 0; $i -lt 12; $i++) {
            try {
                $response = Invoke-RestMethod -Uri "$address/api/v1/health/ready" -TimeoutSec 3
                if ($response.status -in @('ok','ready')) { $healthy = $true; break }
            } catch { Start-Sleep -Milliseconds 400 }
        }
        if (!$healthy -or ($workers | Where-Object HasExited)) { throw "Benchmark server failed at $address." }
    }
    & $K6Path run --quiet --no-color (Join-Path $PSScriptRoot 'search-and-route.js')
    exit $LASTEXITCODE
} finally {
    foreach ($worker in $workers) {
        if (!$worker.HasExited) { Stop-Process -Id $worker.Id }
    }
    [Poputi.BenchmarkPower]::SetThreadExecutionState([uint32]2147483648) | Out-Null
}

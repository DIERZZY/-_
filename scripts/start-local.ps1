[CmdletBinding()]
param(
    [string] $RuntimeDirectory,
    [string] $ProjectDirectory = (Split-Path -Parent $PSScriptRoot),
    [ValidateSet('local', 'testing')][string] $Mode = 'local',
    [string] $GraphBase = 'ural',
    [string] $MapFile,
    [switch] $Demo,
    [switch] $ProductionBuild
)

$ErrorActionPreference = 'Stop'
$repo = (Get-Item -LiteralPath $ProjectDirectory).FullName
if (-not $RuntimeDirectory) {
    $item = Get-Item -LiteralPath (Join-Path $repo '.runtime')
    $RuntimeDirectory = if ($item.LinkType -eq 'Junction') { $item.Target } else { $item.FullName }
}
$runtime = (Get-Item -LiteralPath $RuntimeDirectory).FullName
$api = Join-Path $repo 'apps/api'
$web = Join-Path $repo 'apps/web'
$database = if ($Mode -eq 'testing') { 'poputi_e2e' } else { 'poputi' }
$pw = Join-Path $runtime 'pg-password'
$postgres = Join-Path $runtime 'pg/pgsql/bin'
$pgData = Join-Path $runtime 'pg-data'
$php = (Get-Command php -ErrorAction Stop).Source
$node = (Get-Command node -ErrorAction Stop).Source
$extensionDirectory = Join-Path (Split-Path -Parent $php) 'ext'
$requiredExtensions = @('openssl', 'curl', 'pdo_pgsql', 'mbstring')
$nativePhp = @('-n','-d',('extension_dir="' + $extensionDirectory + '"'))
foreach ($extension in $requiredExtensions) { $nativePhp += @('-d', ('extension=' + $extension)) }
$record = Join-Path $runtime 'local-processes.json'

function Assert-NativeSuccess([string] $task) {
    if ($LASTEXITCODE -ne 0) { throw "$task failed with exit code $LASTEXITCODE" }
}

function Run-Artisan([string[]] $arguments) {
    Push-Location -LiteralPath $api
    try {
        & $php @nativePhp artisan @arguments
        Assert-NativeSuccess 'Artisan'
    } finally { Pop-Location }
}

function Start-LocalService([string] $name, [string] $program, [string[]] $arguments, [string] $cwd) {
    $options = @{
        FilePath = $program
        ArgumentList = $arguments
        WorkingDirectory = $cwd
        WindowStyle = 'Hidden'
        PassThru = $true
        RedirectStandardOutput = (Join-Path $runtime "$name.out.log")
        RedirectStandardError = (Join-Path $runtime "$name.err.log")
    }
    Start-Process @options
}

function Wait-ForAddress([string] $address) {
    for ($i = 0; $i -lt 55; $i++) {
        try {
            $response = Invoke-WebRequest -Uri $address -TimeoutSec 4
            if ($response.StatusCode -eq 200) { return }
        } catch { Start-Sleep -Milliseconds 400 }
    }
    throw "Local service did not respond at $address. See logs in $runtime"
}

if (Test-Path -LiteralPath $record) { throw 'Stop the previous session with scripts/stop-local.ps1 first.' }
if (!(Test-Path -LiteralPath (Join-Path $api 'vendor/autoload.php'))) { throw 'Install Composer dependencies before startup.' }
if (!(Test-Path -LiteralPath (Join-Path $web 'node_modules/next/dist/bin/next'))) { throw 'Install pnpm dependencies before startup.' }

# Laravel's scheduler starts a child PHP process which does not inherit command-line flags.
$baselineIni = Join-Path $runtime 'php-scan/baseline'
$serviceIni = Join-Path $runtime 'php-scan/services'
New-Item -ItemType Directory -Force -Path $baselineIni, $serviceIni | Out-Null
$env:PHP_INI_SCAN_DIR = $baselineIni
$defaultModules = & $php -m
Assert-NativeSuccess 'PHP module inspection'
$extraModules = $requiredExtensions | Where-Object { $_ -notin $defaultModules } | ForEach-Object { 'extension=' + $_ }
[IO.File]::WriteAllLines((Join-Path $serviceIni '90-poputi.ini'), [string[]]@($extraModules), [Text.Encoding]::ASCII)
$env:PHP_INI_SCAN_DIR = $serviceIni

if (!(Test-Path -LiteralPath $pw)) { [IO.File]::WriteAllText($pw, [Guid]::NewGuid().ToString('N')) }
if (!(Test-Path -LiteralPath (Join-Path $pgData 'PG_VERSION'))) {
    & (Join-Path $postgres 'initdb.exe') -D $pgData -U poputi --auth=scram-sha-256 "--pwfile=$pw" --locale=C --encoding=UTF8
    Assert-NativeSuccess 'PostgreSQL initialization'
}
& (Join-Path $postgres 'pg_isready.exe') -h 127.0.0.1 -p 55432 | Out-Null
if ($LASTEXITCODE -ne 0) {
    & (Join-Path $postgres 'pg_ctl.exe') -D $pgData -l (Join-Path $runtime 'postgres.log') -o '-p 55432 -h 127.0.0.1' -w start
    Assert-NativeSuccess 'PostgreSQL startup'
}
$env:PGPASSWORD = [IO.File]::ReadAllText($pw)
$env:DB_CONNECTION = 'pgsql'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '55432'
$env:DB_DATABASE = $database
$env:DB_USERNAME = 'poputi'
$env:DB_PASSWORD = $env:PGPASSWORD
$env:APP_ENV = $Mode
$env:APP_URL = 'http://localhost:18080'
$env:APP_LOCALE = 'ru'
$env:APP_DEBUG = 'false'
$env:HASH_DRIVER = 'argon2id'
$env:ROUTER_URL = 'http://127.0.0.1:5000'
if ($MapFile) { $env:RIDES_MAP_FILE = (Get-Item -LiteralPath $MapFile).FullName }
$env:MAIL_MAILER = 'smtp'
$env:MAIL_HOST = '127.0.0.1'
$env:MAIL_PORT = '1025'
$env:MAIL_FROM_ADDRESS = 'noreply@example.test'
$env:MAIL_FROM_NAME = 'Po Puti'
$env:SESSION_COOKIE = 'poputi_session'
$env:SESSION_SECURE_COOKIE = 'false'
$env:INTERNAL_API_URL = 'http://127.0.0.1:18083'
$env:XDG_DATA_HOME = Join-Path $runtime 'caddy-data'
$env:XDG_CONFIG_HOME = Join-Path $runtime 'caddy-config'
if ($Mode -eq 'testing') { $env:RIDES_TEST_CLOCK_FILE = Join-Path $runtime 'test-clock.txt' }

$client = Join-Path $postgres 'psql.exe'
$knownDatabase = & $client -h 127.0.0.1 -p 55432 -U poputi -d postgres -tA -c "select 1 from pg_database where datname = '$database'"
Assert-NativeSuccess 'Database inspection'
if ($knownDatabase -ne '1') {
    & (Join-Path $postgres 'createdb.exe') -h 127.0.0.1 -p 55432 -U poputi $database
    Assert-NativeSuccess 'Database creation'
}
Remove-Item Env:\PGPASSWORD

$envPath = Join-Path $api '.env'
if (!(Test-Path -LiteralPath $envPath)) { Copy-Item -LiteralPath (Join-Path $api '.env.example') -Destination $envPath }
if (!(Select-String -LiteralPath $envPath -Pattern '^APP_KEY=base64:[A-Za-z0-9+/=]+$' -Quiet)) {
    Run-Artisan @('key:generate','--force','--no-interaction')
}
Run-Artisan @('config:clear')
Run-Artisan @('migrate','--force','--no-interaction')
Run-Artisan @('db:seed','--force','--no-interaction')
$geo = Join-Path $runtime 'geonames/RU.txt'
$mark = Join-Path $runtime "$database.catalogue"
if ((Test-Path -LiteralPath $geo) -and !(Test-Path -LiteralPath $mark)) {
    Run-Artisan @('rides:import-places',$geo,('--regions=' + (Join-Path $runtime 'admin1CodesASCII.txt')))
    Set-Content -LiteralPath $mark -Value (Get-Date -Format o)
}

$services = [ordered]@{}
try {
    $graph = Join-Path $runtime ($GraphBase + '.osrm')
    if (!(Test-Path -LiteralPath ($graph + '.partition'))) { throw "OSRM graph is missing: $graph" }
    $originalPath = $env:PATH
    try {
        $env:PATH = (Join-Path $runtime 'osrm/osrm_bindings.libs') + ';' + $originalPath
        $osrmArgs = @('--algorithm','mld','--ip','127.0.0.1','--port','5000','--threads','4')
        # Memory-map the national dataset to keep startup viable on a workstation.
        if ($GraphBase.StartsWith('russia')) { $osrmArgs += '--mmap=1' }
        $osrmArgs += ('"' + $graph + '"')
        $services.osrm = (Start-LocalService 'osrm' (Join-Path $runtime 'osrm/osrm/bin/osrm-routed.exe') $osrmArgs $runtime).Id
    } finally { $env:PATH = $originalPath }
    Wait-ForAddress 'http://127.0.0.1:5000/nearest/v1/driving/60.6057,56.83893?number=1'
    $services.mail = (Start-LocalService 'mailpit' (Join-Path $runtime 'mailpit/mailpit.exe') @('--smtp','127.0.0.1:1025','--listen','127.0.0.1:8025') $runtime).Id
    if ($Demo) { Run-Artisan @('db:seed','--class=DemoSeeder','--force','--no-interaction') }
    $routerScript = Join-Path $api 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'
    $services.api = (Start-LocalService 'api' $php ($nativePhp + @('-d','opcache.enable_cli=1','-S','127.0.0.1:18083','-t','.',('"' + $routerScript + '"'))) (Join-Path $api 'public')).Id
    $services.queue = (Start-LocalService 'queue' $php ($nativePhp + @('artisan','queue:work','database','--sleep=2','--tries=4')) $api).Id
    $services.scheduler = (Start-LocalService 'schedule' $php ($nativePhp + @('artisan','schedule:work')) $api).Id
    if ($ProductionBuild) {
        $standalone = Join-Path $web '.next/standalone'
        if (!(Test-Path -LiteralPath (Join-Path $standalone 'server.js'))) { throw 'Run pnpm build before starting the production build.' }
        Copy-Item -LiteralPath (Join-Path $web '.next/static') -Destination (Join-Path $standalone '.next') -Recurse -Force
        Copy-Item -LiteralPath (Join-Path $web 'public') -Destination $standalone -Recurse -Force
        $env:HOSTNAME = '127.0.0.1'
        $env:PORT = '13000'
        $services.web = (Start-LocalService 'web' $node @('server.js') $standalone).Id
    } else {
        $services.web = (Start-LocalService 'web' $node @('node_modules/next/dist/bin/next','dev','--webpack','--port','13000','--hostname','127.0.0.1') $web).Id
    }
    $services.proxy = (Start-LocalService 'caddy' (Join-Path $runtime 'caddy/caddy.exe') @('run','--config',('"' + (Join-Path $repo 'infra/Caddyfile.windows') + '"'),'--adapter','caddyfile') $runtime).Id
    $services | ConvertTo-Json | Set-Content -LiteralPath $record -Encoding utf8
    Wait-ForAddress 'http://localhost:18080/api/v1/health/ready'
    Wait-ForAddress 'http://localhost:18080/'
    Write-Output 'Site: http://localhost:18080/'
    Write-Output 'Mailpit: http://localhost:8025/'
} catch {
    # Keep a process record after a partial startup so work can be diagnosed and stopped safely.
    if ($services.Count -gt 0) { $services | ConvertTo-Json | Set-Content -LiteralPath $record -Encoding utf8 }
    throw
}

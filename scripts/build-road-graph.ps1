[CmdletBinding()]
param(
    [Parameter(Mandatory)][string] $RuntimeDirectory,
    [ValidateSet('ural', 'russia', 'russia-road-objects', 'russia-intercity')][string] $Coverage = 'ural',
    [ValidateRange(1,16)][int] $Threads = 4
)

$ErrorActionPreference = 'Stop'
$runtime = (Get-Item -LiteralPath $RuntimeDirectory).FullName
$bin = Join-Path $runtime 'osrm/osrm/bin'
$profile = Join-Path $runtime 'osrm/osrm/share/profiles/car.lua'
$extract = Join-Path $runtime ($Coverage + '.osm.pbf')
$graph = Join-Path $runtime ($Coverage + '.osrm')
if (!(Test-Path -LiteralPath $extract -PathType Leaf)) { throw "OpenStreetMap extract is missing: $extract" }
$oldPath = $env:PATH
try {
    $env:PATH = (Join-Path $runtime 'osrm/osrm_bindings.libs') + ';' + $oldPath
    $extractOptions = @()
    if ($Coverage.StartsWith('russia')) { $extractOptions = @('--disable-location-cache','--driving-side-index','off') }
    & (Join-Path $bin 'osrm-extract.exe') -t $Threads -p $profile @extractOptions $extract
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
    & (Join-Path $bin 'osrm-partition.exe') -t $Threads $graph
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
    & (Join-Path $bin 'osrm-customize.exe') -t $Threads $graph
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
    $hash = (Get-FileHash -LiteralPath $extract -Algorithm SHA256).Hash
    Write-Output "Graph prepared: $graph"
    Write-Output "Source SHA-256: $hash"
} finally { $env:PATH = $oldPath }

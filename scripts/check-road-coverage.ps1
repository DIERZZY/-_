[CmdletBinding()]
param(
    [string] $RouterUrl = 'http://127.0.0.1:5000',
    [ValidateSet('ural', 'russia')][string] $Coverage = 'russia'
)

$ErrorActionPreference = 'Stop'
$routes = @(
    @{ name = 'Екатеринбург → Каменск-Уральский → Курган'; points = '60.60570,56.83893;61.93290,56.41850;65.34110,55.44130' }
)
if ($Coverage -eq 'russia') {
    $routes += @(
        @{ name = 'Москва → Владимир → Нижний Новгород'; points = '37.61556,55.75222;40.40703,56.13655;44.00296,56.32867' },
        @{ name = 'Казань → Пермь'; points = '49.12214,55.78874;56.25017,58.01046' },
        @{ name = 'Новосибирск → Томск'; points = '82.93444,55.04111;84.97437,56.49771' },
        @{ name = 'Владивосток → Уссурийск'; points = '131.87353,43.10562;131.95273,43.79816' },
        @{ name = 'Калининград → Черняховск'; points = '20.51095,54.70649;21.81557,54.63345' },
        @{ name = 'Южно-Сахалинск → Корсаков'; points = '142.73603,46.95407;142.78026,46.63276' }
    )
}

$results = foreach ($route in $routes) {
    $stops = $route.points.Split(';').Count
    $radii = ('300;' * ($stops - 1)) + '300'
    $url = $RouterUrl.TrimEnd('/') + '/route/v1/driving/' + $route.points + '?overview=false&exclude=toll&radiuses=' + $radii
    try {
        $response = Invoke-RestMethod -Uri $url -TimeoutSec 30
        $first = $response.routes | Select-Object -First 1
        $passed = $response.code -eq 'Ok' -and @($first.legs).Count -eq ($stops - 1) -and $first.distance -gt 0
        [pscustomobject]@{
            route = $route.name
            passed = $passed
            legs = @($first.legs).Count
            distance_km = [math]::Round($first.distance / 1000, 1)
        }
    } catch {
        [pscustomobject]@{ route = $route.name; passed = $false; legs = 0; distance_km = 0; status = [string]$_.Exception.Message }
    }
}
$results
if ($results | Where-Object { !$_.passed }) { exit 1 }

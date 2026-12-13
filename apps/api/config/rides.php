<?php

return [
    'router_url' => env('ROUTER_URL', 'http://127.0.0.1:5000'),
    'router_timeout' => (int) env('ROUTER_TIMEOUT', 8),
    'router_driver' => env('ROUTER_DRIVER', 'osrm'),
    'quote_minutes' => 30,
    'overdue_hours' => 24,
    'test_clock_file' => env('RIDES_TEST_CLOCK_FILE'),
    'map_file' => env('RIDES_MAP_FILE', dirname(base_path(), 2).'/infra/geodata/region.pmtiles'),
];

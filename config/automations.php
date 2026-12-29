<?php

declare(strict_types=1);

return [
    // Each process must be explicitly enabled on its own matching host.
    'runners' => [
        'app' => ['name' => 'DynastyIQ', 'host' => env('AUTOMATION_APP_HOST', ''), 'enabled' => (bool) env('AUTOMATION_APP_ENABLED', false)],
        'horizon' => ['name' => 'Horizon', 'host' => env('AUTOMATION_HORIZON_HOST', ''), 'enabled' => (bool) env('AUTOMATION_HORIZON_ENABLED', false)],
    ],
    'heartbeat_seconds' => 90,
    'output_limit' => 24000,
    'process_output_limit' => 1048576,
];

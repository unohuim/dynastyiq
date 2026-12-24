<?php

declare(strict_types=1);

return [
    // Explicit host binding prevents a queue server or another app node operating its own PM2.
    'control_enabled' => (bool) env('DIQ_BOT_CONTROL_ENABLED', false),
    'control_host' => env('DIQ_BOT_CONTROL_HOST', ''),
    'pm2_binary' => env('DIQ_BOT_PM2_BINARY', '/usr/bin/pm2'),
    'pm2_home' => env('DIQ_BOT_PM2_HOME', '/home/forge/.pm2'),
    'heartbeat_stale_seconds' => 90,
    'features' => ['commands', 'welcome', 'roles', 'recruiting', 'reports', 'drafts'],
];

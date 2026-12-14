<?php

declare(strict_types=1);

return [

    'latest_snapshot_wins' => false,

    // Run the coalescing and target event migrations with `php artisan migrate`. Disable it only
    // when coalescing is not used; the package relies on its own schema.
    'load_migrations' => true,

    'coalescing' => [
        'enabled' => false,
        'record_target_events' => false,
        'connection' => null,
        'lease_seconds' => 300,
        'stage_retention_seconds' => 3600,
    ],

    'snapshot_cache' => [
        'store' => null,
        'lock_seconds' => 300,
        'lock_wait_seconds' => 30,
    ],

];

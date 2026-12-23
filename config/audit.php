<?php

declare(strict_types=1);

/*
 * Instituta's overrides of qiick/laravel-audit. Keys left out keep the package defaults.
 */
return [
    // Instituta owns its activity_log table: existing rows were kept and the package's columns added.
    'migrations' => ['load' => false],

    // routes/console.php schedules the purge instead, to record the result of each run.
    // ActivityPurgeLimitService stops a scheduled run a little later if the package has not stopped by itself.
    'prune' => ['schedule' => false, 'max_seconds_per_run' => 25],

    // Keys that hold personal data in Instituta's rows, including older ones. Account erasure replaces their values.
    'personal_keys' => ['identifier', 'last_login_ip', 'last_used_ip', 'user_public_id', 'prompt'],
];

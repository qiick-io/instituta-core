<?php

declare(strict_types=1);

/*
 * Instituta's overrides of qiick/laravel-audit. Keys left out keep the package defaults.
 */
return [
    // Instituta owns its activity_log table: existing rows were kept and the package's columns added.
    'migrations' => ['load' => false],

    // routes/console.php schedules the purge instead, to record the result of each run.
    'prune' => ['schedule' => false],

    // An empty list keeps the IP address, user agent and sign-in identifier of old entries, which the purge removes for good.
    'retention' => filter_var(env('AUDIT_KEEP_VISITOR_DETAILS', false), FILTER_VALIDATE_BOOL) ? ['context_keys' => []] : [],

    // Keys that hold personal data in Instituta's rows, including older ones. Account erasure replaces their values.
    'personal_keys' => ['identifier', 'last_login_ip', 'last_used_ip', 'user_public_id', 'prompt'],
];

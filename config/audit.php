<?php

declare(strict_types=1);

/*
 * Instituta's overrides of qiick/laravel-audit. Keys left out keep the package defaults.
 */
return [
    // Instituta owns its activity_log table: existing rows were kept and the package's columns added.
    'migrations' => ['load' => false],

    // routes/console.php schedules audit:prune instead, to record the result of each run.
    'prune' => ['schedule' => false],

    // shortcut: rows are not sealed, because DeleteUserAction scrubs them itself. Turn this on when
    // account erasure moves to the package's AuditEraser, which keeps sealed chains verifiable.
    'chain' => ['schedule' => false],
];

<?php

declare(strict_types=1);

/*
 * Instituta's overrides of qiick/laravel-audit. Keys left out keep the package defaults.
 *
 * composer.json requires the package from dev-develop until 1.0.0-rc.6 is tagged. Replace that
 * constraint with ^1.0.0-rc.6 when the tag exists.
 */
return [
    // Instituta owns its activity_log table: existing rows were kept and the package's columns added.
    'migrations' => ['load' => false],

    // instituta:prune-activity applies the policy saved in Settings → General and records the result.
    'prune' => ['schedule' => false],

    // shortcut: rows are not sealed, because DeleteUserAction scrubs them itself. Turn this on when
    // account erasure moves to the package's AuditEraser, which keeps sealed chains verifiable.
    'chain' => ['schedule' => false],
];

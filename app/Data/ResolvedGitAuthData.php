<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\GitCredential;

/**
 * Auth material for one Git child process: never put the secret on argv.
 */
readonly class ResolvedGitAuthData
{
    public function __construct(
        public string $username,
        public string $password,
        public ?GitCredential $credential = null,
    ) {}
}

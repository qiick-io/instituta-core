<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * Validates Git credential hosts against INSTITUTA_GIT_ALLOWED_HOSTS (#492).
 */
final class GitAllowedHostService
{
    /**
     * @return list<string>
     */
    public function allowedHosts(): array
    {
        $entries = array_map(trim(...), explode(',', strtolower(Config::string('instituta.ingest.git_allowed_hosts'))));
        $hosts = [];

        foreach ($entries as $entry) {
            if ($entry === '') {
                continue;
            }

            $host = explode(':', $entry, 2)[0];

            if ($host !== '') {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }

    public function assertHostAllowed(string $host): void
    {
        $host = strtolower(trim($host));

        if ($host === '' || ! in_array($host, $this->allowedHosts(), true)) {
            throw new InvalidArgumentException('Git credential host is not on the allowlist.');
        }
    }
}

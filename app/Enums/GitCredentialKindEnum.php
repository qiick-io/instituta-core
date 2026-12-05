<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a Git credential authenticates to an allowed HTTPS host.
 */
enum GitCredentialKindEnum: string
{
    case GithubFineGrained = 'github_fine_grained';
    case HttpsToken = 'https_token';
    case UsernameToken = 'username_token';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Safe, secret-free classification of Git remote authentication failures (#496).
 */
enum GitRemoteAuthFailureEnum: string
{
    case AuthFailed = 'auth_failed';
    case WrongScope = 'wrong_scope';
    case Expired = 'expired';
    case NotVisible = 'not_visible';
    case Unreachable = 'unreachable';
    case AnonymousAccessRefused = 'anonymous_access_refused';

    public function safeMessage(): string
    {
        return match ($this) {
            self::AuthFailed => 'Git authentication failed. Add or renew a credential under Settings → Sources → Connections.',
            self::WrongScope => 'Git authentication succeeded but the token lacks repository Contents read access.',
            self::Expired => 'The Git credential or token has expired. Renew it under Settings → Sources → Connections.',
            self::NotVisible => 'The repository is not visible with this credential (private repo, wrong account, or missing access).',
            self::Unreachable => 'The Git remote could not be reached. Check the URL, allowlist and network.',
            self::AnonymousAccessRefused => 'This repository is private or GitHub refused anonymous access: choose a Git credential.',
        };
    }
}

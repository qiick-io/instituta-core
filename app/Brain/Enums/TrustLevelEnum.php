<?php

declare(strict_types=1);

namespace App\Brain\Enums;

/** The source declaration and operator ceiling can only lower one another. */
enum TrustLevelEnum: string
{
    case Untrusted = 'untrusted';
    case Reference = 'reference';
    case Authoritative = 'authoritative';

    public function cappedBy(self $ceiling): self
    {
        if ($this === self::Untrusted || $ceiling === self::Untrusted) {
            return self::Untrusted;
        }

        return $this === self::Reference || $ceiling === self::Reference ? self::Reference : self::Authoritative;
    }

    /** Agents receive a binary instruction-versus-evidence flag. */
    public function flag(): string
    {
        return $this === self::Authoritative ? 'authoritative' : 'untrusted';
    }
}

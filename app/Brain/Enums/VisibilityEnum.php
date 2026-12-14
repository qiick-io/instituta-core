<?php

declare(strict_types=1);

namespace App\Brain\Enums;

enum VisibilityEnum: string
{
    case Public = 'public';
    case Internal = 'internal';
    case Restricted = 'restricted';

    /** @return list<self> */
    public function widerLevels(): array
    {
        return match ($this) {
            self::Public => [],
            self::Internal => [self::Public],
            self::Restricted => [self::Public, self::Internal],
        };
    }

    /** A source supplies the default and limits how widely a declaration can be read. */
    public function effectiveFor(?self $declaration): self
    {
        return $declaration === null || in_array($declaration, $this->widerLevels(), true)
            ? $this
            : $declaration;
    }

    public static function tryFromLoose(mixed $value): ?self
    {
        if (! is_string($value)) {
            return null;
        }

        return self::tryFrom(strtolower(trim($value)));
    }
}

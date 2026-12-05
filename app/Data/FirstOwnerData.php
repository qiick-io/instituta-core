<?php

declare(strict_types=1);

namespace App\Data;

/** Validated organisation and account details shared by the first-owner entry points. */
readonly class FirstOwnerData
{
    public function __construct(
        public string $organisationName,
        public string $organisationSlug,
        public string $companyName,
        public string $firstName,
        public ?string $lastName,
        public string $email,
        #[\SensitiveParameter] public string $password,
    ) {}
}

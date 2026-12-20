<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ContractErrorCodeEnum;

/** A document authority refusal is audited after its write transaction rolls back. */
final class NativeAuthorityRefusedException extends ContractException
{
    public function __construct(string $context = '')
    {
        parent::__construct(ContractErrorCodeEnum::Forbidden, $context.'Native document classification and changes to authoritative content require owner or delegated publish access.');
    }
}

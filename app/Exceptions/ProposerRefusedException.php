<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ContractErrorCodeEnum;
use App\Enums\ReviewBlockEnum;

/** The key behind an open proposal can no longer vouch for it. The block says why. */
final class ProposerRefusedException extends ContractException
{
    public function __construct(public readonly ReviewBlockEnum $block, string $message)
    {
        parent::__construct(ContractErrorCodeEnum::Forbidden, $message);
    }
}

<?php

declare(strict_types=1);

namespace App\Enums;

enum NativePublishingModeEnum: string
{
    case Direct = 'direct';
    case Publishers = 'publishers';
    case AlwaysReview = 'always_review';
}

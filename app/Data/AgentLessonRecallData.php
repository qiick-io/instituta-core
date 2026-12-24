<?php

declare(strict_types=1);

namespace App\Data;

use SensitiveParameter;

/** HTTP MCP recall selectors. The context tool validates these before use. */
final readonly class AgentLessonRecallData
{
    public const int MAX_FOCUS_LENGTH = 1000;

    public function __construct(
        public ?string $activity,
        #[SensitiveParameter] public ?string $focus,
        // The product selected or, for a broader credential, the only one the task names.
        public ?string $productId = null,
    ) {}
}

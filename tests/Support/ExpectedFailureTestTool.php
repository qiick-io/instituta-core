<?php

declare(strict_types=1);

namespace Tests\Support;

use Laravel\Mcp\Server\Tool;
use Throwable;

final class ExpectedFailureTestTool extends Tool
{
    public function name(): string
    {
        return 'expected_failure';
    }

    public function handle(): never
    {
        $exception = app('test.mcp.expected_failure');
        assert($exception instanceof Throwable);

        throw $exception;
    }
}

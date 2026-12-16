<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Mcp\Servers\HttpBrainServer;

final class ExpectedFailureTestServer extends HttpBrainServer
{
    protected array $tools = [ExpectedFailureTestTool::class];
}

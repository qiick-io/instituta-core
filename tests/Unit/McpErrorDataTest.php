<?php

declare(strict_types=1);

use App\Data\McpErrorData;
use App\Enums\ContractErrorCodeEnum;

it('prefixes tool error text with the machine code', function (ContractErrorCodeEnum $code, string $message, string $expected): void {
    expect((new McpErrorData($code))->text($message))->toBe($expected);
})->with([
    'session_unavailable' => [ContractErrorCodeEnum::SessionUnavailable, 'Open context again without session.', '[session_unavailable] Open context again without session.'],
    'not_found' => [ContractErrorCodeEnum::NotFound, 'No matching document.', '[not_found] No matching document.'],
    'validation_failed' => [ContractErrorCodeEnum::ValidationFailed, 'Send non-empty text.', '[validation_failed] Send non-empty text.'],
    'rate_limited' => [ContractErrorCodeEnum::RateLimited, 'API key rate limit exceeded.', '[rate_limited] API key rate limit exceeded.'],
    'embeddings_disabled' => [ContractErrorCodeEnum::EmbeddingsDisabled, 'Embeddings are disabled on this install.', '[embeddings_disabled] Embeddings are disabled on this install.'],
    'request_failed' => [ContractErrorCodeEnum::RequestFailed, 'The MCP tool request failed.', '[request_failed] The MCP tool request failed.'],
]);

it('names validation fields and lists retry seconds in tool error text', function (): void {
    $retryable = new McpErrorData(ContractErrorCodeEnum::DatabaseUnavailable, retryAfterSeconds: 5);

    expect((new McpErrorData(ContractErrorCodeEnum::ValidationFailed, ['lesson_focus' => ['Too long.']]))
        ->text('Too long.'))
        ->toBe('[validation_failed] field lesson_focus: Too long.')
        ->and($retryable->text('The database is temporarily unavailable. Try again later.'))
        ->toBe('[database_unavailable] The database is temporarily unavailable. Try again later. Retry after 5 s.')
        ->and((new McpErrorData(ContractErrorCodeEnum::DatabaseTimeout, retryAfterSeconds: 5))
            ->text('The MCP database time limit was reached. Narrow the request or try again later.'))
        ->toBe('[database_timeout] The MCP database time limit was reached. Narrow the request or try again later. Retry after 5 s.')
        ->and((new McpErrorData(ContractErrorCodeEnum::RateLimited, retryAfterSeconds: 60))
            ->text('API key rate limit exceeded.'))
        ->toBe('[rate_limited] API key rate limit exceeded. Retry after 60 s.');
});

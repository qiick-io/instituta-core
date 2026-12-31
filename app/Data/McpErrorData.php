<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractRateLimitedException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/** Additive recovery information for tools and JSON-RPC errors, independent of the legacy text. */
final readonly class McpErrorData
{
    public const string META_KEY = 'instituta/error';

    /** @param array<string, list<string>> $errors */
    public function __construct(
        private ContractErrorCodeEnum $code,
        private array $errors = [],
        private ?int $retryAfterSeconds = null,
    ) {}

    /**
     * Tool error text for clients that only surface `content[].text`: `[code]` plus optional
     * `field …:` prefixes and `Retry after N s.` when {@see $retryAfterSeconds} is set.
     */
    public function text(string $message): string
    {
        $detail = $message;
        if ($this->errors !== []) {
            $fields = implode(', ', array_keys($this->errors));
            // Some messages already start with their field name; name it once.
            $detail = 'field '.$fields.': '.(str_starts_with($message, $fields.': ') ? substr($message, strlen($fields) + 2) : $message);
        }

        $text = '['.$this->code->value.'] '.$detail;

        if ($this->retryAfterSeconds !== null && $this->retryAfterSeconds > 0) {
            $text .= ' Retry after '.$this->retryAfterSeconds.' s.';
        }

        return $text;
    }

    /** @return array{code: string, retryable: bool, hint: string, errors?: array<string, list<string>>, retry_after_seconds?: int} */
    public function toArray(): array
    {
        [$retryable, $hint] = match ($this->code) {
            ContractErrorCodeEnum::DatabaseTimeout => [true, 'Narrow the request, or retry a read later.'],
            ContractErrorCodeEnum::DatabaseUnavailable => [true, 'Wait before retrying a read.'],
            ContractErrorCodeEnum::RateLimited => [true, 'Wait for the rate-limit window to reset.'],
            ContractErrorCodeEnum::Unauthenticated => [false, 'Authenticate with a valid connection.'],
            ContractErrorCodeEnum::SessionUnavailable => [false, 'Call instituta_context without session or cursor.'],
            ContractErrorCodeEnum::ValidationFailed => [false, 'Correct the arguments using the tool schema.'],
            ContractErrorCodeEnum::EmbeddingsDisabled => [false, 'Use keyword mode.'],
            ContractErrorCodeEnum::NotFound => [false, 'Check the reference in your current scope.'],
            ContractErrorCodeEnum::Forbidden, ContractErrorCodeEnum::AbilityMissing => [false, 'Check the connection’s scope for this operation.'],
            default => [false, 'Use the tool description and the error message to correct the request.'],
        };

        return [
            'code' => $this->code->value,
            'retryable' => $retryable,
            'hint' => $hint,
            ...($this->errors === [] ? [] : ['errors' => $this->errors]),
            ...($this->retryAfterSeconds === null ? [] : ['retry_after_seconds' => $this->retryAfterSeconds]),
        ];
    }

    /** Preserve isError and the text response for clients that ignore metadata. */
    public function response(string $message): ResponseFactory
    {
        return Response::make(Response::error($this->text($message)))->withMeta(self::META_KEY, $this->toArray());
    }

    /** Tool-level rate limits: structured meta, visible retry text, and a matching `Retry-After` header. */
    public static function rateLimitedToolResponse(string $refusal, int $retryAfterSeconds): ResponseFactory
    {
        request()->attributes->set(ContractRateLimitedException::REQUEST_ATTRIBUTE, $retryAfterSeconds);

        return (new self(ContractErrorCodeEnum::RateLimited, retryAfterSeconds: $retryAfterSeconds))->response($refusal);
    }
}

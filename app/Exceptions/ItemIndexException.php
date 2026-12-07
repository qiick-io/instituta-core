<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Database\Eloquent\JsonEncodingException;
use Illuminate\Database\QueryException;
use JsonException;
use RuntimeException;

/** An item-local failure whose message can be shown without exposing query bindings. */
final class ItemIndexException extends RuntimeException
{
    public function __construct(
        public readonly string $path,
        public readonly ?string $stableKey,
        string $message,
        JsonException|JsonEncodingException|QueryException|null $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }

    public static function forFailure(string $path, ?string $stableKey, JsonException|JsonEncodingException|QueryException $exception): self
    {
        $message = 'The item contains data that could not be encoded.';

        if ($exception instanceof QueryException) {
            $sqlState = (string) $exception->getCode();

            if (preg_match('/\A(?:22|23)[A-Z0-9]{3}\z/', $sqlState) !== 1) {
                throw $exception;
            }

            $message = 'The database rejected the item data (SQLSTATE '.$sqlState.').';
        }

        return new self($path, $stableKey, $message, $exception);
    }
}

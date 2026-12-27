<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use Illuminate\Support\Facades\Validator;

/** Refuses unknown and invalid tool arguments without repeating a submitted value. */
trait ValidatesToolArgumentsTrait
{
    /** @return array<string, mixed> Laravel validation rules for the tool's arguments. */
    abstract protected function argumentRules(): array;

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     *
     * @throws ContractException
     */
    protected function validatedArguments(array $arguments): array
    {
        $rules = $this->argumentRules();

        $argumentNames = array_filter(array_keys($rules), static fn (string $name): bool => ! str_contains($name, '.'));
        if (array_diff(array_keys($arguments), $argumentNames) !== []) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'An argument is not accepted by this tool.');
        }

        // Laravel skips the enum, uuid and pattern rules for an empty text, which would then reach the tool.
        $empty = array_keys(array_filter($arguments, static fn (mixed $argument): bool => is_string($argument) && trim($argument) === ''));
        if ($empty !== []) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Invalid value for '.implode(', ', $empty).'.');
        }

        $validator = Validator::make($arguments, $rules);

        if ($validator->fails()) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Invalid value for '.implode(', ', array_keys($validator->failed())).'.');
        }

        /** @var array<string, mixed> $validated */
        $validated = $validator->validated();

        return $validated;
    }
}

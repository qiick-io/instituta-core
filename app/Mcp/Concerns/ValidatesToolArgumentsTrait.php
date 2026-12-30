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

        // Check a list's outer limit before Laravel expands its wildcard rules.
        foreach ($argumentNames as $name) {
            $value = $arguments[$name] ?? null;
            $fieldRules = $rules[$name];
            if (! is_array($value) || ! is_array($fieldRules) || ! in_array('array', $fieldRules, true)) {
                continue;
            }

            foreach ($fieldRules as $rule) {
                if (is_string($rule) && str_starts_with($rule, 'max:') && count($value) > (int) substr($rule, 4)) {
                    throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Invalid value for '.$name.'.');
                }
            }
        }

        $validator = Validator::make($arguments, $rules);

        if ($validator->fails()) {
            $paths = array_values(array_unique(array_map(fn (string $path): string => $this->rulePath($path, array_keys($rules)), array_keys($validator->failed()))));

            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Invalid value for '.implode(', ', $paths).'.');
        }

        /** @var array<string, mixed> $validated */
        $validated = $validator->validated();

        return $validated;
    }

    /**
     * The rule a failed path belongs to, so an error names only paths of the schema. A wildcard path such as
     * candidates.*.title stands for every index, because a caller can choose the keys of a nested object.
     *
     * @param  list<string>  $ruleNames
     */
    private function rulePath(string $path, array $ruleNames): string
    {
        if (in_array($path, $ruleNames, true)) {
            return $path;
        }

        foreach ($ruleNames as $ruleName) {
            if (str_contains($ruleName, '*')
                && preg_match('/\A'.str_replace('\\*', '[^.]+', preg_quote($ruleName, '/')).'\z/u', $path) === 1) {
                return $ruleName;
            }
        }

        return 'an argument';
    }
}

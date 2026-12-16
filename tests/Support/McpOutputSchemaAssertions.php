<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use stdClass;

/** Checks the JSON Schema keywords used by the advertised MCP output contracts. */
final readonly class McpOutputSchemaAssertions
{
    /** @param  array<string, stdClass>  $schemas */
    private function __construct(private array $schemas) {}

    public static function fromDiscovery(TestResponse $response): self
    {
        $result = self::result($response);
        $schemas = [];
        foreach ($result->tools as $tool) {
            Assert::assertInstanceOf(stdClass::class, $tool->outputSchema ?? null, $tool->name);
            $schemas[$tool->name] = $tool->outputSchema;
        }

        return new self($schemas);
    }

    /** @return list<string> */
    public function tools(): array
    {
        return array_keys($this->schemas);
    }

    public function assertOutput(string $tool, TestResponse $response): void
    {
        Assert::assertArrayHasKey($tool, $this->schemas);
        $result = self::result($response);
        Assert::assertFalse($result->isError ?? false, json_encode($result, JSON_THROW_ON_ERROR));
        Assert::assertObjectHasProperty('structuredContent', $result);
        self::assertValue($result->structuredContent, $this->schemas[$tool], $tool);
    }

    private static function result(TestResponse $response): stdClass
    {
        // Decoding as objects preserves the wire distinction between {} and [].
        $message = json_decode((string) $response->assertOk()->getContent(), flags: JSON_THROW_ON_ERROR);
        Assert::assertInstanceOf(stdClass::class, $message->result ?? null, json_encode($message, JSON_THROW_ON_ERROR));

        return $message->result;
    }

    private static function assertValue(mixed $value, stdClass $schema, string $path): void
    {
        // Fail when a new validation keyword needs support instead of silently ignoring it.
        Assert::assertSame([], array_values(array_diff(array_keys(get_object_vars($schema)), [
            'type', 'enum', 'properties', 'required', 'items', 'description', 'additionalProperties',
        ])), $path);
        if (isset($schema->type)) {
            $type = match (true) {
                $value instanceof stdClass => 'object',
                is_array($value) => 'array',
                is_bool($value) => 'boolean',
                is_string($value) => 'string',
                is_int($value), is_float($value) && floor($value) === $value => 'integer',
                is_float($value) => 'number',
                $value === null => 'null',
            };
            $types = (array) $schema->type;
            Assert::assertTrue(in_array($type, $types, true) || ($type === 'integer' && in_array('number', $types, true)), $path.' has type '.$type);
        }

        if (isset($schema->enum)) {
            Assert::assertContains($value, $schema->enum, $path.' must match an enum value');
        }

        if ($value instanceof stdClass) {
            if (($schema->additionalProperties ?? true) === false) {
                Assert::assertSame([], array_diff_key(get_object_vars($value), get_object_vars($schema->properties ?? new stdClass)), $path.' has unexpected properties');
            }

            foreach ($schema->required ?? [] as $property) {
                Assert::assertObjectHasProperty($property, $value, $path);
            }
            foreach ($schema->properties ?? [] as $property => $propertySchema) {
                if (property_exists($value, $property)) {
                    self::assertValue($value->{$property}, $propertySchema, $path.'.'.$property);
                }
            }
        }

        if (is_array($value) && isset($schema->items)) {
            foreach ($value as $index => $item) {
                self::assertValue($item, $schema->items, $path.'.'.$index);
            }
        }
    }
}

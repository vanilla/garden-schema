<?php
/**
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Schema\Tests;

use Garden\Schema\Invalid;
use Garden\Schema\ObjectPlan;
use Garden\Schema\ObjectPlanProperty;
use Garden\Schema\Schema;
use Garden\Schema\Tests\Fixtures\ChildEntity;
use Garden\Schema\Tests\Fixtures\IntEnum;
use Garden\Schema\Tests\Fixtures\InterpretedSchema;
use Garden\Schema\Tests\Fixtures\TestEnum;
use Garden\Schema\ValidationException;
use Garden\Schema\ValidationField;
use PHPUnit\Framework\TestCase;

/**
 * Validating with compiled plans has to give the same results, errors and callbacks as interpreting the schema.
 */
class ObjectPlanTest extends TestCase {
    /**
     * Schema nodes that cover every kind of compiled property, and the ones that are delegated.
     *
     * @return array<string, array>
     */
    private static function nodes(): array {
        return [
            'any' => [],
            'integer' => ['type' => 'integer'],
            'integerRange' => ['type' => 'integer', 'minimum' => 2, 'maximum' => 5],
            'timestamp' => ['type' => 'integer', 'format' => 'timestamp'],
            'number' => ['type' => 'number'],
            'boolean' => ['type' => 'boolean'],
            'string' => ['type' => 'string'],
            'stringLength' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 4],
            'stringNotEmpty' => ['type' => 'string', 'minLength' => 1],
            'stringBytes' => ['type' => 'string', 'maxLength' => 5, 'maxByteLength' => 4],
            'pattern' => ['type' => 'string', 'pattern' => '^a'],
            'email' => ['type' => 'string', 'format' => 'email'],
            'dateTime' => ['type' => 'string', 'format' => 'date-time'],
            'date' => ['type' => 'string', 'format' => 'date'],
            'uuid' => ['type' => 'string', 'format' => 'uuid'],
            'enum' => ['type' => 'string', 'enum' => ['apple', 'b']],
            'stringEnum' => ['type' => 'string', 'enumClassName' => TestEnum::class],
            'integerEnum' => ['type' => 'integer', 'enumClassName' => IntEnum::class],
            'multiple' => ['type' => ['integer', 'string']],
            'null' => ['type' => 'null'],
            'array' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'styled' => ['type' => 'array', 'style' => 'form', 'items' => ['type' => 'integer']],
            'object' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
            'allOf' => ['allOf' => [['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]]],
            'entity' => ['entityClassName' => ChildEntity::class] + ChildEntity::getSchema()->getSchemaArray(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function values(): array {
        return [
            'null' => null, 'empty' => '', 'zero' => 0, 'three' => 3, 'negative' => -7, 'big' => PHP_INT_MAX,
            'float' => 1.5, 'whole float' => 2.0, 'nan' => NAN, 'true' => true, 'false' => false,
            'int string' => '12', 'padded int' => ' 3 ', 'float string' => '1.25', 'exponent' => '1e3', 'yes' => 'yes', 'off' => 'off',
            'apple' => 'apple', 'abc' => 'abc', 'long' => 'abcdefghij', 'multibyte' => 'ééé', 'emoji' => "\u{1F600}\u{1F600}", 'broken utf8' => "\xff\xfe",
            'email' => 'a@example.com', 'date' => '2026-01-02', 'rfc3339' => '2026-01-02T03:04:05+00:00', 'bad date' => '2026-99-99',
            'mutable date' => new \DateTime('2026-01-02'), 'immutable date' => new \DateTimeImmutable('2026-01-02'),
            'uuid' => '018f3b5e-7e6c-7c5a-9d3b-2f1e4a6b8c7d',
            'enum value' => TestEnum::cases()[0]->value, 'enum case' => TestEnum::cases()[0], 'int enum' => IntEnum::cases()[0],
            'int enum string' => (string)IntEnum::cases()[0]->value,
            'empty array' => [], 'list' => [1, '2'], 'bad list' => [1, 'x'], 'csv' => '1,2',
            'object' => ['id' => 1], 'object with extra' => ['ID' => '5', 'x' => 1], 'bad object' => ['id' => 'x'],
            'entity instance' => ChildEntity::from(['id' => 'kid']), 'stdClass' => new \stdClass(), 'ArrayObject' => new \ArrayObject(['id' => 1]),
        ];
    }

    /**
     * Validate and describe the outcome, including any errors and notices.
     *
     * @param Schema $schema
     * @param mixed $data
     * @param array $options
     * @return string
     */
    private static function outcome(Schema $schema, mixed $data, array $options = []): string {
        $notices = [];
        set_error_handler(function (int $level, string $message) use (&$notices): bool {
            $notices[] = $message;
            return true;
        });
        try {
            $result = $schema->validate($data, $options);
        } catch (ValidationException $ex) {
            $result = ['message' => $ex->getMessage(), 'code' => $ex->getCode(), 'errors' => $ex->getValidation()->getErrors()];
        } catch (\Throwable $ex) {
            $result = [$ex::class, preg_replace('/, called in.*/', '', $ex->getMessage())];
        } finally {
            restore_error_handler();
        }

        return print_r($notices, true) . self::describe($result);
    }

    /**
     * Describe a value with its exact types.
     *
     * @param mixed $value
     * @return string
     */
    private static function describe(mixed $value): string {
        ob_start();
        var_dump($value);

        // Object handles differ between runs.
        return preg_replace('/#\d+ \(/', '# (', ob_get_clean());
    }

    /**
     * Assert that compiled and interpreted validation agree.
     *
     * @param array $schemaArray
     * @param mixed $data
     * @param array $options
     * @param callable|null $configure Applied to both schemas.
     */
    private static function assertParity(array $schemaArray, mixed $data, array $options = [], ?callable $configure = null): void {
        $compiled = new Schema($schemaArray);
        $interpreted = new InterpretedSchema($schemaArray);
        if ($configure !== null) {
            $configure($compiled);
            $configure($interpreted);
        }

        self::assertSame(self::outcome($interpreted, $data, $options), self::outcome($compiled, $data, $options));
    }

    /**
     * Every kind of property has to handle every value the same, whether it is required, optional or nullable.
     *
     * @param array $node
     * @dataProvider provideNodes
     */
    public function testValueParity(array $node): void {
        foreach ([[], ['nullable' => true], ['default' => 'fallback'], ['readOnly' => true], ['writeOnly' => true]] as $extra) {
            foreach ([[], ['required' => ['value']]] as $required) {
                $schema = ['type' => 'object', 'properties' => ['value' => $extra + $node, 'last' => ['type' => 'string']]] + $required;
                foreach ([[], ['sparse' => true], ['request' => true], ['response' => true]] as $options) {
                    self::assertParity($schema, ['last' => 'x'], $options);
                    foreach (self::values() as $value) {
                        self::assertParity($schema, ['value' => $value, 'last' => 'x'], $options);
                    }
                }
            }
        }
    }

    /**
     * @return iterable<string, array{array}>
     */
    public static function provideNodes(): iterable {
        foreach (self::nodes() as $name => $node) {
            yield $name => [$node];
        }
    }

    /**
     * Keys can match in a different case, repeat or be unknown, which flags and `additionalProperties` react to.
     */
    public function testKeyParity(): void {
        $properties = ['id' => ['type' => 'integer'], 'Name' => ['type' => 'string'], 'a/b~c' => ['type' => 'integer'], '7' => ['type' => 'integer']];
        $schemas = [
            ['type' => 'object', 'properties' => $properties, 'required' => ['id']],
            ['type' => 'object', 'properties' => $properties, 'additionalProperties' => ['type' => 'integer']],
            ['type' => 'object', 'properties' => $properties, 'additionalProperties' => true],
            ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'ID' => ['type' => 'string']]],
            ['type' => 'object', 'properties' => ['id' => new Schema(['type' => 'integer'])]],
        ];
        $rows = [
            ['id' => 1, 'Name' => 'x', 'a/b~c' => 2, 7 => 3],
            ['ID' => 1, 'name' => 'x', 'A/B~C' => 'bad'],
            ['id' => 1, 'ID' => 2], ['ID' => 2, 'id' => 1], ['Id' => 3, 'iD' => 4],
            ['id' => null], ['id' => ''], ['id' => 'bad', 7 => 'bad'], ['id' => 1, 'extra' => 5, 'other' => 'x'], ['id' => 1, 99 => 1], [],
        ];
        $flags = [0, Schema::VALIDATE_EXTRA_PROPERTY_NOTICE, Schema::VALIDATE_EXTRA_PROPERTY_EXCEPTION, Schema::VALIDATE_STRING_LENGTH_AS_UNICODE];
        foreach ($schemas as $schema) {
            foreach ($rows as $row) {
                foreach ($flags as $flag) {
                    $configure = fn(Schema $target) => $target->setFlags($flag);
                    self::assertParity($schema, $row, [], $configure);
                    self::assertParity($schema, new \ArrayObject($row), [], $configure);
                }
            }
        }
    }

    /**
     * Rows with random combinations of values, so errors in one property are followed by other properties and rows.
     */
    public function testListParity(): void {
        mt_srand(42);
        $nodes = self::nodes();
        $values = array_values(self::values());
        $list = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => $nodes, 'required' => ['integer', 'string', 'object']]];
        for ($i = 0; $i < 300; $i++) {
            $rows = [];
            for ($j = 0; $j < 3; $j++) {
                $row = [];
                foreach ($nodes as $name => $_) {
                    if (mt_rand(0, 3) > 0) {
                        $row[$name] = $values[mt_rand(0, count($values) - 1)];
                    }
                }
                $rows[] = $row;
            }
            self::assertParity($list, $rows);
        }
    }

    /**
     * Filters and validators run once, in the same order and with the same arguments, for valid and invalid data.
     */
    public function testCallbackParity(): void {
        $schemaArray = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'created' => ['type' => 'string', 'format' => 'date-time'],
                'child' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
            ],
            'required' => ['id', 'name'],
        ];
        $rows = [
            ['id' => 1, 'name' => 'x', 'created' => '2026-01-02', 'child' => ['id' => 4]],
            ['id' => '1', 'name' => 5, 'child' => ['id' => 'bad']],
            ['id' => 'bad', 'name' => 'reject'],
            ['id' => 1, 'name' => 'blame id', 'created' => 'bad'],
            [],
        ];
        foreach ($rows as $row) {
            $logs = [];
            $outcomes = [];
            foreach ([Schema::class, InterpretedSchema::class] as $class) {
                $log = [];
                $record = function (string $callback, mixed $value, ValidationField $field) use (&$log): void {
                    $log[] = [$callback, self::describe($value), $field->getName(), $field->getSchemaPath(), $field->getOptions()];
                };
                $schema = new $class($schemaArray);
                foreach (['', 'id', 'name', 'child', 'child/properties/id'] as $path) {
                    $schema->addFilter($path, function ($value, $field) use ($record, $path) {
                        $record("filter $path", $value, $field);
                        return $value;
                    });
                    $schema->addValidator($path, function ($value, $field) use ($record, $path) {
                        $record("validator $path", $value, $field);
                        if ($value === 'blame id') {
                            $field->getValidation()->addError('created', 'required', []);
                        }
                        return $value !== 'reject';
                    });
                }
                $schema->addFormatFilter('date-time', function ($value, $field) use ($record) {
                    $record('format filter', $value, $field);
                    return $value;
                });
                $outcomes[] = self::outcome($schema, $row);
                $logs[] = $log;
            }
            $this->assertSame($outcomes[1], $outcomes[0]);
            $this->assertSame($logs[1], $logs[0]);
            $this->assertNotEmpty($logs[0]);
        }
    }

    /**
     * Callbacks take effect right away, but don't recompile the schema. Neither does cloning it.
     */
    public function testAddingCallbacksKeepsThePlan(): void {
        $schema = new Schema(['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']]]);
        $schema->validate(['id' => 1]);
        $plan = $this->getPlan($schema);

        $clone = (clone $schema)
            ->addValidator('id', fn(int $id): bool => $id > 5)
            ->addValidator('', fn(array $clean): bool => count($clean) === 2)
            ->addFilter('name', fn(string $name): string => strtoupper($name));

        $this->assertSame(['id' => 6, 'name' => 'BOB'], $clone->validate(['id' => 6, 'name' => 'Bob']));
        $this->assertFalse($clone->isValid(['id' => 1, 'name' => 'Bob']));
        $this->assertFalse($clone->isValid(['id' => 6]));
        $this->assertTrue($schema->isValid(['id' => 1]));
        $this->assertSame($plan, $this->getPlan($clone));
        $this->assertSame($plan, $this->getPlan($schema));
    }

    /**
     * Changing a schema after it was compiled takes effect, however it is changed.
     */
    public function testChangedSchemaIsRecompiled(): void {
        $schema = new Schema(['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]);
        $this->assertSame(['id' => 5], $schema->validate(['id' => '5']));

        $clone = clone $schema;
        $clone->setField('properties/id/minimum', 10);
        $this->assertFalse($clone->isValid(['id' => 5]));
        $this->assertTrue($schema->isValid(['id' => 5]));

        $schema->merge(new Schema(['properties' => ['name' => ['type' => 'string']], 'required' => ['name']]));
        $schema['required'] = ['name'];
        $this->assertFalse($schema->isValid(['id' => 5]));
        $this->assertSame(['id' => 5, 'name' => 'x'], $schema->validate(['id' => 5, 'name' => 'x']));
    }

    /**
     * Common values must not silently fall back to being delegated.
     */
    public function testCommonValuesAreSettledByThePlan(): void {
        $common = [
            'any' => 1, 'integer' => '12', 'number' => 3, 'boolean' => '1', 'string' => 'x', 'stringNotEmpty' => 'x',
            'stringBytes' => 'abc', 'dateTime' => '2026-01-02', 'stringEnum' => 'one', 'integerEnum' => 1,
        ];
        foreach ($common as $name => $value) {
            $property = new ObjectPlanProperty($name, self::nodes()[$name], '', true);
            $this->assertNotSame(Invalid::value(), $property->tryClean($value), $name);
        }
    }

    /**
     * Get the compiled plan of a schema's root.
     *
     * @param Schema $schema
     * @return ObjectPlan|null
     */
    private function getPlan(Schema $schema): ?ObjectPlan {
        $owner = (fn(): object => $this->planOwner)->call($schema);

        return ObjectPlan::get($owner, '', $schema->getSchemaArray());
    }
}

<?php
/**
 * Time the validation, hydration and serialization of entities.
 *
 * Usage: XDEBUG_MODE=off php -d opcache.enable_cli=1 benchmarks/entities.php
 *
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

use Garden\Schema\Entity;
use Garden\Schema\Schema;

require __DIR__ . '/../vendor/autoload.php';

const ROW_COUNT = 1000;
const RUN_COUNT = 11;

enum BenchStatus: string {
    case Open = 'open';
    case Closed = 'closed';
}

class BenchChild extends Entity {
    public int $id;
    public string $name;
    public ?string $url = null;
    public bool $isActive;
    public int $count;
}

/**
 * Declare an entity with a number of properties and create a valid row for it.
 *
 * @param string $class
 * @param int $propertyCount
 * @return array
 */
function declareEntity(string $class, int $propertyCount): array {
    $code = 'public DateTimeImmutable $created; public DateTimeImmutable $updated; public BenchStatus $status; public BenchChild $child;'
        . '#[Garden\Schema\MaxLength(100)] public string $title;';
    $row = [
        'created' => '2026-01-02T03:04:05+00:00',
        'updated' => '2026-02-02 03:04:05',
        'status' => 'open',
        'child' => ['id' => 1, 'name' => 'Bob', 'url' => null, 'isActive' => true, 'count' => 4],
        'title' => 'A title',
    ];
    $samples = ['int' => 12, 'string' => 'Some text', 'bool' => true, '?string' => 'More text', 'float' => 1.5, '?int' => null];
    $types = array_keys($samples);
    for ($i = count($row); $i < $propertyCount; $i++) {
        $type = $types[$i % count($types)];
        $code .= "public $type \$property$i;";
        $row["property$i"] = $samples[$type];
    }
    eval("class $class extends " . Entity::class . " { $code }");

    return $row;
}

/**
 * Get the median time of a callback in milliseconds.
 *
 * @param callable $callback
 * @return float
 */
function measure(callable $callback): float {
    $times = [];
    for ($i = 0; $i < RUN_COUNT; $i++) {
        $start = hrtime(true);
        $callback();
        $times[] = (hrtime(true) - $start) / 1e6;
    }
    sort($times);

    return $times[intdiv(RUN_COUNT, 2)];
}

printf("Milliseconds per %d rows\n%-12s%10s%10s%12s%12s%16s%10s\n", ROW_COUNT, 'properties', 'from()', 'list', 'validator', 'invalid', 'fromValidated()', 'toArray()');
foreach ([20, 30, 50] as $propertyCount) {
    $class = "BenchEntity$propertyCount";
    $row = declareEntity($class, $propertyCount);
    $rows = array_fill(0, ROW_COUNT, $row);
    $invalidRows = array_fill(0, ROW_COUNT, ['property5' => []] + $row);
    $listSchema = Schema::parse([':a' => $class]);
    $validatorSchema = (clone $class::getSchema())
        ->addValidator('title', fn(string $title): bool => $title !== '')
        ->addValidator('', fn(array $clean): bool => !empty($clean));
    $clean = $class::getSchema()->validate($row);
    $entities = array_map([$class, 'from'], $rows);

    printf(
        "%-12d%10.2f%10.2f%12.2f%12.2f%16.2f%10.2f\n",
        $propertyCount,
        measure(fn() => array_map([$class, 'from'], $rows)),
        measure(fn() => $listSchema->validate($rows)),
        measure(fn() => array_map(fn(array $row) => $class::fromValidated($validatorSchema->validate($row)), $rows)),
        measure(fn() => array_map([$class::getSchema(), 'isValid'], $invalidRows)),
        measure(fn() => array_map(fn(array $row) => $class::fromValidated($row), array_fill(0, ROW_COUNT, $clean))),
        measure(fn() => array_map(fn(Entity $entity) => $entity->toArray(), $entities)),
    );
}

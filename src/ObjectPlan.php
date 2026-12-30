<?php
/**
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Schema;

/**
 * An object schema compiled into a flat list of properties, so validating a row doesn't interpret the schema again.
 *
 * A plan only depends on the schema array. Filters, validators, flags and validation options are read while validating,
 * so changing those never makes a plan stale.
 *
 * @internal
 */
final class ObjectPlan {
    /**
     * Plans by schema path, for each owner. An entry is the schema node that was compiled and its plan.
     *
     * @var \WeakMap<object, \ArrayObject<string, array{array, ObjectPlan|null}>>|null
     */
    private static ?\WeakMap $cache = null;

    /** @var array<string, ObjectPlanProperty> By property name. */
    public readonly array $properties;

    /** @var array<string, true> The lowercase name of every property. */
    private readonly array $lowercaseNames;

    /**
     * @param array $node The object schema.
     * @param string $path The schema path of the object.
     */
    private function __construct(array $node, string $path) {
        $required = array_flip($node['required'] ?? []);
        $properties = [];
        $lowercaseNames = [];
        foreach ($node['properties'] as $name => $property) {
            $properties[$name] = new ObjectPlanProperty($name, $property, $path, isset($required[$name]));
            $lowercaseNames[strtolower($name)] = true;
        }
        $this->properties = $properties;
        $this->lowercaseNames = $lowercaseNames;
    }

    /**
     * Get the plan for an object schema, compiling it if there is none or the schema has changed.
     *
     * @param object $owner Identifies the schema that the node belongs to. Plans are freed along with it.
     * @param string $path The schema path of the object.
     * @param array $node The object schema.
     * @return ObjectPlan|null Returns null if the schema can't be compiled.
     */
    public static function get(object $owner, string $path, array $node): ?ObjectPlan {
        self::$cache ??= new \WeakMap();
        $plans = self::$cache[$owner] ??= new \ArrayObject();
        [$compiledNode, $plan] = $plans[$path] ?? [null, null];

        // Comparing an array to itself is a pointer check, so this only does real work after a schema was changed.
        if ($compiledNode !== $node) {
            $plan = self::canCompile($node) ? new self($node, $path) : null;
            $plans[$path] = [$node, $plan];
        }

        return $plan;
    }

    /**
     * Whether an object schema has a shape that can be compiled.
     *
     * @param array $node The object schema.
     * @return bool
     */
    private static function canCompile(array $node): bool {
        $properties = $node['properties'] ?? null;
        if (!is_array($properties)) {
            return false;
        }

        $lowercaseNames = [];
        foreach ($properties as $name => $property) {
            // References are resolved per value because the lookup can change.
            if (!$property instanceof Schema && (!is_array($property) || !empty($property['$ref']))) {
                return false;
            }
            $lowercaseNames[strtolower($name)] = true;
        }

        // Names that only differ by case compete for the same value.
        return count($lowercaseNames) === count($properties);
    }

    /**
     * Whether any key of some data is a property name in a different case.
     *
     * @param array $data
     * @return bool
     */
    public function hasCaseVariant(array $data): bool {
        foreach (array_diff_key($data, $this->properties) as $key => $_) {
            if (isset($this->lowercaseNames[strtolower((string)$key)])) {
                return true;
            }
        }
        return false;
    }
}

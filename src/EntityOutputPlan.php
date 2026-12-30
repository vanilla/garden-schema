<?php
/**
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Schema;

/**
 * An entity schema compiled into the list of properties to output when converting an entity to an array.
 *
 * @internal
 */
final class EntityOutputPlan {
    /**
     * Plans by the entity schema they were compiled from, which also frees them when the schema cache is invalidated.
     *
     * @var \WeakMap<Schema, EntityOutputPlan>|null
     */
    private static ?\WeakMap $cache = null;

    /** @var array<string, bool> The properties to output, in order, and whether they can hold a value that needs conversion. */
    public readonly array $properties;

    /** @var array<string, \BackedEnum> The variants of properties that don't inherit the variant of the entity. */
    public readonly array $nestedVariants;

    /**
     * @param array $schemaProperties The `properties` of the entity schema.
     * @param array<string, EntityPropertyInfo> $infos The entity's properties, by name.
     */
    private function __construct(private readonly array $schemaProperties, array $infos) {
        $properties = [];
        $nestedVariants = [];
        foreach ($schemaProperties as $name => $property) {
            // Schema-only properties are private or protected. They are documented, but can't be encoded.
            if (!empty($property['x-schema-only'])) {
                continue;
            }
            $properties[$name] = !isset($infos[$name]) || !$infos[$name]->isScalar;
            if (isset($property['x-nested-serialization-variant'])) {
                $nestedVariants[$name] = $property['x-nested-serialization-variant'];
            }
        }
        $this->properties = $properties;
        $this->nestedVariants = $nestedVariants;
    }

    /**
     * Get the plan for an entity schema, compiling it if there is none or the schema has changed.
     *
     * @param Schema $schema The schema of an entity class for a variant.
     * @param array<string, EntityPropertyInfo> $infos The entity's properties, by name.
     * @return EntityOutputPlan
     */
    public static function get(Schema $schema, array $infos): EntityOutputPlan {
        self::$cache ??= new \WeakMap();
        $schemaProperties = $schema->getSchemaArray()['properties'] ?? [];
        $plan = self::$cache[$schema] ?? null;
        if ($plan === null || $plan->schemaProperties !== $schemaProperties) {
            $plan = new self($schemaProperties, $infos);
            self::$cache[$schema] = $plan;
        }

        return $plan;
    }
}

<?php
/**
 * @author Todd Burry <todd@vanillaforums.com>
 * @copyright 2009-2018 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Schema;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use ReflectionClass;
use ReflectionEnum;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;

/**
 * Base class for strongly-typed data objects that automatically generate schemas from properties.
 *
 * Entities implement ArrayAccess for convenience. Note that offsetSet() and direct property
 * assignment do NOT perform validation. Use Entity::from() for validated construction, or
 * call $entity->validate() after modifications to verify the entity's current state.
 *
 * Entities support multiple schema variants for different API use cases:
 * - Full: Complete entity with all properties (default)
 * - Fragment: Reduced version for lists, omitting large fields
 * - Mutable: Fields that can be modified by consumers
 * - Create: Includes create-only fields
 * - Internal: For system/internal use
 *
 * Use ExcludeFromVariant and IncludeOnlyInVariant attributes to control which
 * properties appear in each variant. You can also define custom variant enums.
 *
 * The serializationVariant controls which properties are included in toArray() and JSON output.
 *
 * @template-implements \ArrayAccess<array-key, mixed>
 */
abstract class Entity implements EntityInterface, \ArrayAccess, \JsonSerializable {
    use EntityTrait;

    /**
     * Cache for field name maps, keyed by class name.
     *
     * @var array<string, EntityFieldNameMap>
     */
    private static array $fieldNameMaps = [];

    /**
     * Canonical property names that were set via update().
     *
     * @var string[]
     */
    private array $updatedFields = [];

    /**
     * Build and return the schema for this entity using reflection.
     *
     * @param \BackedEnum|null $variant The schema variant to generate. Defaults to SchemaVariant::Full.
     *                                   You can use SchemaVariant or any custom BackedEnum.
     * @return Schema
     */
    #[\Override]
    public static function getSchema(?\BackedEnum $variant = null): Schema {
        return static::getStaticSchema($variant ?? SchemaVariant::Full);
    }

    /**
     * Get the cached schema built from the class's attributes, ignoring any `getSchema()` override.
     *
     * Subclasses may override `getSchema()` to add request-time validators. Per-row work like hydration and
     * serialization only needs what the attributes define, so it reads this instead and never runs the override.
     *
     * @param \BackedEnum $variant The schema variant.
     * @return Schema
     */
    protected static function getStaticSchema(\BackedEnum $variant): Schema {
        $class = static::class;

        return EntitySchemaCache::getOrCreate($class, $variant, function () use ($class, $variant) {
            $result = static::buildSchema($class, $variant);
            $allCanonicalProperties = array_keys($result->getSchemaArray()['properties'] ?? []);
            foreach (static::getFieldNameMap()->canonicalToAlt as $canonicalName => $altName) {
                if ($altName !== $canonicalName && in_array($altName, $allCanonicalProperties)) {
                    throw new \InvalidArgumentException("Conflict found for on properties '{$canonicalName}' and '{$altName}'. Property '{$canonicalName}' has a primary alt name of '{$altName}', but there is already a property with the canonical name '{$altName}'. ");
                }
            }
            return $result;
        });
    }

    /**
     * Get the `properties` of the cached schema built from the class's attributes, ignoring any `getSchema()` override.
     *
     * @param \BackedEnum $variant The schema variant.
     * @return array<string, array>
     */
    protected static function getStaticSchemaProperties(\BackedEnum $variant): array {
        return static::getStaticSchema($variant)->getSchemaArray()['properties'] ?? [];
    }

    /**
     * Get the reflection metadata of every non-static property of this class, built once per class.
     *
     * Type analysis is only done for public, non-excluded properties. Those are the ones that are hydrated.
     *
     * @return array<string, EntityPropertyInfo> By property name.
     */
    private static function getPropertyInfos(): array {
        return EntitySchemaCache::getMetadata(static::class, static function (): array {
            $infos = [];
            foreach ((new ReflectionClass(static::class))->getProperties() as $property) {
                if ($property->isStatic()) {
                    continue;
                }
                $infos[$property->getName()] = self::buildPropertyInfo($property);
            }
            return $infos;
        });
    }

    /**
     * Collect the facts hydration needs about a property.
     *
     * @param ReflectionProperty $property
     * @return EntityPropertyInfo
     */
    private static function buildPropertyInfo(ReflectionProperty $property): EntityPropertyInfo {
        $isPublic = $property->isPublic();
        $isExcluded = self::isPropertyExcluded($property);
        $type = $isPublic && !$isExcluded ? self::getPropertyType($property) : null;
        $typeName = $type?->getName();
        $kind = EntityPropertyInfo::KIND_PLAIN;
        $hasEntityDefault = false;

        if ($type !== null && !$type->isBuiltin()) {
            $hasEntityDefault = is_subclass_of($typeName, EntityDefaultInterface::class);
            $kind = match (true) {
                $typeName === EntityInterface::class => EntityPropertyInfo::KIND_ENTITY_INTERFACE,
                is_subclass_of($typeName, EntityInterface::class) => EntityPropertyInfo::KIND_ENTITY,
                is_subclass_of($typeName, \BackedEnum::class) => EntityPropertyInfo::KIND_ENUM,
                $typeName === \ArrayObject::class || is_subclass_of($typeName, \ArrayObject::class) => EntityPropertyInfo::KIND_ARRAY_OBJECT,
                $typeName === \DateTimeImmutable::class || is_subclass_of($typeName, \DateTimeImmutable::class) => EntityPropertyInfo::KIND_DATE_TIME,
                $typeName === UuidInterface::class || is_subclass_of($typeName, UuidInterface::class) => EntityPropertyInfo::KIND_UUID,
                default => EntityPropertyInfo::KIND_OTHER,
            };
        }

        return new EntityPropertyInfo(
            $property->getName(),
            $isPublic,
            $isExcluded,
            $typeName,
            $type?->allowsNull() ?? false,
            $property->hasDefaultValue(),
            $hasEntityDefault,
            $kind,
        );
    }

    /**
     * Build a schema for the given class and variant.
     *
     * @param class-string $class The entity class to build a schema for.
     * @param \BackedEnum $variant The schema variant to build.
     * @return Schema
     */
    protected static function buildSchema(string $class, \BackedEnum $variant): Schema {
        $reflection = new ReflectionClass($class);
        // Get all properties, not just public - non-public properties with PropertySchema will be schema-only
        $properties = EntityReflectionUtils::getSortedProperties($reflection, null);
        $properties = self::sortPropertiesBySchemaOrder($properties);
        $schemaProperties = [];
        $required = [];
        $includedProperties = [];

        foreach ($properties as $property) {
            if ($property->isStatic()) {
                continue;
            }

            if (self::isPropertyExcluded($property)) {
                continue;
            }

            // For non-public properties, only include if they have a PropertySchema attribute.
            // This allows schema-only properties that appear in getSchema() but won't be encoded/decoded
            // (since we can't set private/protected properties from a parent class).
            $isSchemaOnly = false;
            if (!$property->isPublic()) {
                $hasPropertySchema = !empty($property->getAttributes(PropertySchemaInterface::class, \ReflectionAttribute::IS_INSTANCEOF));
                if (!$hasPropertySchema) {
                    continue;
                }
                $isSchemaOnly = true;
            }

            // Check if property should be included in this variant
            if (!self::isPropertyInVariant($property, $variant)) {
                continue;
            }

            $propertyName = $property->getName();
            $propertySchema = self::buildPropertySchema($property, $class, $variant);

            // Mark schema-only properties so toArray() can skip them
            if ($isSchemaOnly) {
                $propertySchema['x-schema-only'] = true;
            }

            $schemaProperties[$propertyName] = $propertySchema;
            $includedProperties[] = $property;

            // Schema-only properties can't be set from outside, so they should never be required
            if (!$isSchemaOnly && self::isPropertyRequired($property)) {
                $required[] = $propertyName;
            }
        }

        $schemaArray = [
            'type' => 'object',
            'properties' => $schemaProperties,
        ];
        if (!empty($required)) {
            $schemaArray['required'] = $required;
        }

        $schema = new Schema($schemaArray);

        // Collect alt names and add filter for property name mapping
        // Only include alt names for properties that are in this variant
        $altNameMapping = CollectedAltNameMapping::collect($includedProperties);
        if (!$altNameMapping->isEmpty()) {
            $schema->addFilter('', function (mixed $data) use ($altNameMapping) {
                if (!is_array($data)) {
                    return $data;
                }
                return $altNameMapping->mapProperties($data);
            });
        }

        // Collect sub-property mappings and add filter for nested property construction
        $subPropertyMappings = CollectedSubPropertyMappings::collect($includedProperties);
        if (!$subPropertyMappings->isEmpty()) {
            $schema->addFilter('', function (mixed $data) use ($subPropertyMappings) {
                if (!is_array($data)) {
                    return $data;
                }
                return $subPropertyMappings->mapProperties($data);
            });
        }

        return $schema;
    }

    /**
     * Check if a property should be included in a specific schema variant.
     *
     * The logic is:
     * 1. If IncludeOnlyInVariant is present, only include in those specific variants
     * 2. If ExcludeFromVariant is present, exclude from those specific variants
     * 3. Otherwise, include in all variants (default behavior)
     *
     * @param ReflectionProperty $property The property to check.
     * @param \BackedEnum $variant The variant to check against.
     * @return bool True if the property should be included in the variant.
     */
    private static function isPropertyInVariant(ReflectionProperty $property, \BackedEnum $variant): bool {
        // Check for IncludeOnlyInVariant first (takes precedence)
        $includeOnlyAttrs = $property->getAttributes(IncludeOnlyInVariant::class);
        if (!empty($includeOnlyAttrs)) {
            $includeOnly = $includeOnlyAttrs[0]->newInstance();
            return $includeOnly->includesVariant($variant);
        }

        // Check for ExcludeFromVariant
        $excludeAttrs = $property->getAttributes(ExcludeFromVariantInterface::class, \ReflectionAttribute::IS_INSTANCEOF);
        foreach ($excludeAttrs as $excludeAttr) {
            $exclude = $excludeAttr->newInstance();
            if ($exclude->excludesVariant($variant)) {
                return false;
            }
        }

        // Default: include in all variants
        return true;
    }

    /**
     * Clear the cached schema for a specific class or all classes.
     *
     * Useful for testing or scenarios where entity definitions may change at runtime.
     *
     * @param class-string|null $class The class to clear cache for, or null to clear all.
     * @param \BackedEnum|null $variant The specific variant to clear, or null to clear all variants for the class.
     */
    public static function invalidateSchemaCache(?string $class = null, ?\BackedEnum $variant = null): void {
        if ($class === null) {
            EntitySchemaCache::invalidateAll();
            self::$fieldNameMaps = [];
        } else {
            EntitySchemaCache::invalidate($class, $variant);
            unset(self::$fieldNameMaps[$class]);
        }
    }

    /**
     * Get the cached field name map for this entity class.
     *
     * The map is built once per class from reflection and cached statically.
     * It contains bidirectional mappings between canonical property names and their
     * primary alt names (from PropertyAltNames), as well as MapSubProperties instances.
     *
     * @return EntityFieldNameMap
     */
    private static function getFieldNameMap(): EntityFieldNameMap {
        $class = static::class;
        if (!isset(self::$fieldNameMaps[$class])) {
            $map = EntityFieldNameMap::build($class);
            self::$fieldNameMaps[$class] = $map;
        }
        return self::$fieldNameMaps[$class];
    }

    /**
     * Convert a single field name between canonical and primary alt name formats.
     *
     * Uses PropertyAltNames and MapSubProperties attributes to determine the mapping.
     *
     * For PropertyAltNames, the canonical name is the PHP property name and the alt name
     * is the primary alt name (e.g. 'name' <-> 'user_name').
     *
     * For MapSubProperties, keys and mappings produce dot-notation canonical paths:
     * - Keys: 'authorID' (alt) <-> 'author.authorID' (canonical)
     * - Mappings: 'metadata.authorEmail' (alt) <-> 'author.email' (canonical)
     *
     * If the field name has no mapping for the target format, the original name is returned unchanged.
     *
     * @param string $fieldName The field name to convert.
     * @param EntityFieldFormat $targetFormat The target format to convert to.
     * @return string The converted field name, or the original if no mapping exists.
     */
    public static function convertFieldName(string $fieldName, EntityFieldFormat $targetFormat): string {
        return static::getFieldNameMap()->convertFieldName($fieldName, $targetFormat);
    }

    /**
     * Convert an array of field names between canonical and primary alt name formats.
     *
     * Uses the PropertyAltNames attribute to determine the mappings. Field names with
     * no mapping for the target format are returned unchanged.
     *
     * @param string[] $fieldNames The field names to convert.
     * @param EntityFieldFormat $targetFormat The target format to convert to.
     * @return string[] The converted field names.
     */
    public static function convertFieldNames(array $fieldNames, EntityFieldFormat $targetFormat): array {
        return array_map(
            fn(string $name) => static::convertFieldName($name, $targetFormat),
            $fieldNames,
        );
    }

    /**
     * Hydrate an entity instance from already-validated data.
     *
     * This method skips validation and directly assigns properties.
     * Use this when the data has already been validated by the schema.
     *
     * @param array $clean The validated data array.
     * @param \BackedEnum|null $variant The schema variant used for validation. Defaults to Full.
     *                                   This is passed to nested entities during hydration.
     * @return static
     */
    #[\Override]
    public static function fromValidated(array $clean, ?\BackedEnum $variant = null): static {
        /**
         * @psalm-suppress UnsafeInstantiation
         * Late static binding is by design: fromValidated() constructs the called entity subclass.
         */
        $entity = new static();
        $schemaProperties = static::getStaticSchemaProperties($variant ?? SchemaVariant::Full);

        foreach (static::getPropertyInfos() as $info) {
            if (!$info->isPublic || $info->isExcluded) {
                continue;
            }

            $name = $info->name;

            // Handle properties not provided in the input
            if (!array_key_exists($name, $clean)) {
                if ($info->hasEntityDefault) {
                    // The property type implements EntityDefaultInterface
                    /**
                     * @psalm-suppress InvalidStringClass
                     * @psalm-suppress UndefinedClass
                     * $info->typeName is the reflected property type for this kind; dynamic dispatch is by design.
                     */
                    $entity->{$name} = $info->typeName::default();
                } elseif ($info->typeName !== null && $info->allowsNull && !$info->hasDefault) {
                    // Initialize nullable properties with null if not provided
                    $entity->{$name} = null;
                }
                continue;
            }

            $entity->setValidatedProperty($info, $clean[$name], $schemaProperties, $variant);
        }

        return $entity;
    }

    /**
     * Set a validated property value on the entity, performing type coercion as needed.
     *
     * Handles conversion of arrays to nested entities, enum values to enum instances,
     * arrays to ArrayObject, strings to DateTimeImmutable/UUID, etc.
     *
     * @param EntityPropertyInfo $info The property to set.
     * @param mixed $value The validated value to set.
     * @param array $schemaProperties The schema properties array for entity array detection.
     * @param \BackedEnum|null $variant The variant for nested entity hydration.
     */
    private function setValidatedProperty(EntityPropertyInfo $info, mixed $value, array $schemaProperties, ?\BackedEnum $variant): void {
        $name = $info->name;
        $typeName = $info->typeName;

        switch ($info->kind) {
            case EntityPropertyInfo::KIND_ENTITY_INTERFACE:
                // Handle properties typed as the EntityInterface interface itself
                // We can't call fromValidated() on an interface, so only assign existing instances
                if ($value === null) {
                    $this->{$name} = null;
                } elseif ($value instanceof EntityInterface) {
                    $this->{$name} = $value;
                }
                // Skip assignment for non-EntityInterface values (e.g., arrays)
                // since we don't know which concrete class to instantiate
                return;
            case EntityPropertyInfo::KIND_ENTITY:
                // Handle nested entities - both Entity subclasses and other EntityInterface implementations
                if ($value === null) {
                    $this->{$name} = null;
                    return;
                }
                if (!$value instanceof $typeName) {
                    /**
                     * @psalm-suppress InvalidStringClass
                     * @psalm-suppress UndefinedClass
                     * $typeName is the reflected property type for this kind; dynamic dispatch is by design.
                     */
                    $value = $typeName::fromValidated($value, $variant);
                }
                break;
            case EntityPropertyInfo::KIND_ENUM:
                // Handle enum conversion if Schema didn't already convert it
                if (!$value instanceof $typeName && $value !== null) {
                    /**
                     * @psalm-suppress InvalidStringClass
                     * @psalm-suppress UndefinedClass
                     * $typeName is the reflected property type for this kind; dynamic dispatch is by design.
                     */
                    $value = $typeName::from($value);
                }
                break;
            case EntityPropertyInfo::KIND_ARRAY_OBJECT:
                // Convert array to ArrayObject instance
                if (is_array($value)) {
                    /**
                     * @psalm-suppress InvalidStringClass
                     * @psalm-suppress UndefinedClass
                     * $typeName is the reflected property type for this kind; dynamic instantiation is by design.
                     */
                    $value = new $typeName($value);
                }
                break;
            case EntityPropertyInfo::KIND_DATE_TIME:
                // A property typed as DateTimeImmutable uses the configured date class.
                // A property typed as a specific subclass keeps that subclass.
                if ($value !== null && ($value instanceof \DateTimeInterface || is_string($value))) {
                    $dateClass = $typeName !== null && $typeName !== \DateTimeImmutable::class && is_subclass_of($typeName, \DateTimeImmutable::class) ? $typeName : null;
                    $value = Schema::createDate($value, $dateClass);
                }
                break;
            case EntityPropertyInfo::KIND_UUID:
                // Convert to UUID if not already
                if ($value !== null && !$value instanceof UuidInterface && is_string($value)) {
                    // First check if it's a valid UUID string format (36 chars with dashes, or 32 hex chars)
                    if (Uuid::isValid($value)) {
                        $value = Uuid::fromString($value);
                    } elseif (strlen($value) === 16 && !ctype_print($value)) {
                        // If not a valid string format, try parsing as 16-byte binary
                        // Only accept as bytes if it contains non-printable characters (actual binary data)
                        $value = Uuid::fromBytes($value);
                    }
                }
                break;
            case EntityPropertyInfo::KIND_PLAIN:
                if (is_array($value)) {
                    // Handle arrays of nested entities via PropertySchema attribute
                    $propertySchema = $schemaProperties[$name] ?? [];
                    $itemsEntityClass = $propertySchema['items']['entityClassName'] ?? null;
                    if ($itemsEntityClass && is_subclass_of($itemsEntityClass, self::class)) {
                        $value = array_map(function ($item) use ($itemsEntityClass, $variant) {
                            if ($item instanceof $itemsEntityClass) {
                                return $item;
                            }
                            if (is_array($item)) {
                                return $itemsEntityClass::fromValidated($item, $variant);
                            }
                            return $item;
                        }, $value);
                    }
                }
                break;
        }

        $this->{$name} = $value;
    }

    /**
     * Build a schema array for a property.
     *
     * @param ReflectionProperty $property
     * @param class-string $currentClass The class currently being built (to detect self-reference).
     * @param \BackedEnum $variant The schema variant being generated.
     * @return array
     */
    private static function buildPropertySchema(ReflectionProperty $property, string $currentClass, \BackedEnum $variant): array {
        $schema = [];
        $type = self::getPropertyType($property);

        // Check for NestedVariant attribute to determine which variant to use for nested entities
        $nestedVariant = self::getNestedVariantForProperty($property, $variant);

        if ($type !== null) {
            $typeName = $type->getName();
            if ($type->isBuiltin()) {
                $schemaType = self::mapBuiltinType($typeName);
                if ($schemaType !== null) {
                    $schema['type'] = $schemaType;
                }
            } else {
                if ($typeName === EntityInterface::class) {
                    // Handle properties typed as the EntityInterface interface itself
                    // Since we don't know the concrete type, just mark as generic object
                    $schema['type'] = 'object';
                } elseif (is_subclass_of($typeName, EntityInterface::class)) {
                    // Handle nested entities - both Entity subclasses and other EntityInterface implementations
                    // For self-referencing entities, don't recursively get the full schema
                    // Just mark with entityClassName and let Schema handle it lazily
                    if ($typeName === $currentClass) {
                        $schema['type'] = 'object';
                        $schema['entityClassName'] = $typeName;
                    } else {
                        // Use the resolved nested variant for the child entity's schema
                        $nestedSchema = is_subclass_of($typeName, self::class)
                            ? $typeName::getStaticSchema($nestedVariant)
                            : $typeName::getSchema($nestedVariant);
                        $schema = $nestedSchema->getSchemaArray();
                        $schema['entityClassName'] = $typeName;
                    }

                    // If the entity implements EntityDefaultInterface, include the default in schema
                    if (is_subclass_of($typeName, EntityDefaultInterface::class)) {
                        /** @var class-string<Entity&EntityDefaultInterface> $typeName */
                        $defaultInstance = $typeName::default();
                        $schema['default'] = $defaultInstance->toArray();
                    }
                } elseif (is_subclass_of($typeName, \BackedEnum::class)) {
                    $schema = self::buildEnumSchema($typeName);
                } elseif ($typeName === \ArrayObject::class || is_subclass_of($typeName, \ArrayObject::class)) {
                    $schema['type'] = 'object';
                } elseif ($typeName === \DateTimeImmutable::class || is_subclass_of($typeName, \DateTimeImmutable::class)) {
                    $schema['type'] = 'string';
                    $schema['format'] = 'date-time';
                } elseif ($typeName === UuidInterface::class || is_subclass_of($typeName, UuidInterface::class)) {
                    $schema['type'] = 'string';
                    $schema['format'] = 'uuid';
                } else {
                    throw new \InvalidArgumentException("Unsupported property type {$typeName}.");
                }
            }

            if ($type->allowsNull()) {
                $schema['nullable'] = true;
            }
        }

        if ($property->hasDefaultValue()) {
            $schema['default'] = $property->getDefaultValue();
        }

        $attributeSchema = self::getPropertySchemaAttribute($property);
        if ($attributeSchema !== null) {
            $baseSchema = new Schema($schema);
            $baseSchema->merge($attributeSchema);
            $schema = $baseSchema->getSchemaArray();
        }

        // Store the nested variant in schema metadata if different from parent variant
        // This allows toArray() to read it without reflection on every call
        if ($nestedVariant !== $variant) {
            $schema['x-nested-serialization-variant'] = $nestedVariant;
        }

        return $schema;
    }

    /**
     * Get the variant to use for a nested entity's schema based on NestedVariant attribute.
     *
     * @param ReflectionProperty $property The property to check.
     * @param \BackedEnum $parentVariant The parent entity's schema variant.
     * @return \BackedEnum The resolved variant for the nested entity schema.
     */
    private static function getNestedVariantForProperty(ReflectionProperty $property, \BackedEnum $parentVariant): \BackedEnum {
        $attributes = $property->getAttributes(NestedVariant::class);
        if (empty($attributes)) {
            return $parentVariant;
        }

        $nestedVariant = $attributes[0]->newInstance();
        return $nestedVariant->resolveVariant($parentVariant);
    }

    /**
     * Get the declared property type or throw when unions/intersections are used.
     *
     * @param ReflectionProperty $property
     * @return ReflectionNamedType|null
     */
    private static function getPropertyType(ReflectionProperty $property): ?ReflectionNamedType {
        $type = $property->getType();
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            throw new \InvalidArgumentException("Union and intersection types are not supported for {$property->getName()}.");
        }

        return $type instanceof ReflectionNamedType ? $type : null;
    }

    /**
     * Map builtin PHP types to schema types.
     *
     * @param string $typeName
     * @return string|null
     */
    private static function mapBuiltinType(string $typeName): ?string {
        return match ($typeName) {
            'string' => 'string',
            'int' => 'integer',
            'float' => 'number',
            'array' => 'array',
            'bool' => 'boolean',
            default => null,
        };
    }

    /**
     * Build a schema array for a backed enum.
     *
     * @param class-string<\BackedEnum> $enumClass
     * @return array
     */
    private static function buildEnumSchema(string $enumClass): array {
        $reflection = new ReflectionEnum($enumClass);
        $backingType = $reflection->getBackingType();
        if ($backingType === null) {
            throw new \InvalidArgumentException("Enum {$enumClass} must be backed.");
        }

        $typeName = $backingType->getName();
        $schemaType = $typeName === 'int' ? 'integer' : 'string';

        return [
            'type' => $schemaType,
            'enumClassName' => $enumClass,
        ];
    }

    /**
     * Determine if a property is required.
     *
     * A property is required if it must always be present in validated data.
     * Properties with defaults are still required because the schema will apply the default.
     *
     * @param ReflectionProperty $property
     * @return bool
     */
    private static function isPropertyRequired(ReflectionProperty $property): bool {
        // Check for explicit Required attribute first - this overrides nullability
        $requiredAttributes = $property->getAttributes(Required::class);
        if (!empty($requiredAttributes)) {
            return true;
        }

        $type = self::getPropertyType($property);

        // Properties without a type hint are implicitly mixed/nullable, so optional
        if ($type === null) {
            return false;
        }

        // Nullable properties are optional
        if ($type->allowsNull()) {
            return false;
        }

        // Properties with defaults are still required - the schema will apply the default
        // This ensures they're always present in the output

        return true;
    }

    /**
     * Sort properties by SchemaOrder attribute.
     *
     * Properties with a SchemaOrder attribute come first, sorted by their order
     * value in ascending order. Properties without SchemaOrder retain their original
     * declaration order and appear after all ordered properties.
     *
     * @param ReflectionProperty[] $properties
     * @return ReflectionProperty[]
     */
    private static function sortPropertiesBySchemaOrder(array $properties): array {
        // Separate properties with and without SchemaOrder
        $ordered = [];
        $unordered = [];

        foreach ($properties as $property) {
            $attributes = $property->getAttributes(SchemaOrder::class);
            if (!empty($attributes)) {
                $schemaOrder = $attributes[0]->newInstance();
                $ordered[] = ['property' => $property, 'order' => $schemaOrder->getOrder()];
            } else {
                $unordered[] = $property;
            }
        }

        // Sort the ordered properties by their order value (ascending)
        usort($ordered, fn($a, $b) => $a['order'] <=> $b['order']);

        // Combine: ordered properties first, then unordered in their original order
        $result = array_map(fn($item) => $item['property'], $ordered);
        return array_merge($result, $unordered);
    }

    /**
     * Determine if a property is excluded from schema via ExcludeFromSchema attribute.
     *
     * @param ReflectionProperty $property
     * @return bool
     */
    private static function isPropertyExcluded(ReflectionProperty $property): bool {
        $attributes = $property->getAttributes(ExcludeFromSchema::class);
        return !empty($attributes);
    }

    /**
     * Extract and merge all PropertySchema attributes into a single Schema.
     *
     * Multiple PropertySchema attributes (including subclasses) are merged in order
     * using Schema::merge(). This allows stacking multiple schema customizations
     * and creating reusable schema helper attributes.
     *
     * @param ReflectionProperty $property
     * @return Schema|null Returns the merged schema, or null if no attributes found.
     */
    private static function getPropertySchemaAttribute(ReflectionProperty $property): ?Schema {
        $attributes = $property->getAttributes(PropertySchemaInterface::class, \ReflectionAttribute::IS_INSTANCEOF);
        if (empty($attributes)) {
            return null;
        }

        $mergedSchema = null;
        foreach ($attributes as $attribute) {
            $propertySchemaAttr = $attribute->newInstance();
            $attributeSchema = $propertySchemaAttr->getSchema();

            if ($mergedSchema === null) {
                $mergedSchema = $attributeSchema;
            } else {
                $mergedSchema->merge($attributeSchema);
            }
        }

        return $mergedSchema;
    }

    /**
     * Convert the entity to an array.
     *
     * Recursively converts nested entities and arrays of entities to arrays.
     * BackedEnum values are converted to their backing values.
     *
     * If a variant is provided, only properties included in that variant will be serialized.
     * The variant is propagated to nested entities, unless a property has a #[NestedVariant]
     * attribute that specifies a different variant for that nested entity.
     *
     * @param \BackedEnum|null $variant Optional variant to filter properties. If provided, sets the serializationVariant.
     * @param EntityFieldFormat $format The format to use for the field names.
     *
     * @return array
     */
    #[\Override]
    public function toArray(?\BackedEnum $variant = null, EntityFieldFormat $format = EntityFieldFormat::Canonical): array {
        return match ($format) {
            EntityFieldFormat::Canonical => $this->toCanonicalArray($variant),
            EntityFieldFormat::PrimaryAltName => $this->toAltArray($variant),
        };
    }

    /**
     * Convert the entity to an array using canonical property names.
     *
     * This contains the core serialization logic. Recursively converts nested entities
     * and arrays of entities to arrays. BackedEnum values are converted to their backing values.
     *
     * @param \BackedEnum|null $variant Optional variant to filter properties.
     * @return array
     */
    protected function toCanonicalArray(?\BackedEnum $variant = null): array {
        // If variant is explicitly passed, use it; otherwise use the instance's serializationVariant
        $effectiveVariant = $variant ?? $this->serializationVariant;

        $result = [];

        // Get schema properties for the effective variant (or full schema if no variant)
        // This is cached, so no reflection overhead here
        $schemaProperties = static::getStaticSchemaProperties($effectiveVariant ?? SchemaVariant::Full);

        // get_object_vars returns only initialized properties, avoiding reflection
        $initializedProperties = get_object_vars($this);

        foreach ($schemaProperties as $name => $propertySchema) {
            if (!array_key_exists($name, $initializedProperties)) {
                continue;
            }

            // Skip schema-only properties (private/protected with PropertySchema attribute)
            // These are in the schema for documentation but can't be encoded/decoded
            if (!empty($propertySchema['x-schema-only'])) {
                continue;
            }

            $value = $initializedProperties[$name];

            // Read nested variant from cached schema metadata (set during schema generation)
            // This avoids reflection on every toArray() call
            $nestedVariant = $propertySchema['x-nested-serialization-variant'] ?? $effectiveVariant;

            $result[$name] = $this->valueToArrayWithVariant($value, $nestedVariant);
        }

        return $result;
    }

    /**
     * Convert the entity to an array using alternative property names.
     *
     * This method does a toCanonicalArray() and then reverses the PropertyAltNames and MapSubProperties
     * mappings. This allows you to decode an entity from alt names and serialize it back to
     * the original structure.
     *
     * For PropertyAltNames: Uses the primaryAltName instead of the main property name.
     * For MapSubProperties: Extracts values from nested properties back to their original locations.
     *
     * @param \BackedEnum|null $variant Optional variant to filter properties.
     * @return array
     */
    protected function toAltArray(?\BackedEnum $variant = null): array {
        $effectiveVariant = $variant ?? $this->serializationVariant;

        // Start with the canonical array output, then reverse all mappings
        $result = $this->toCanonicalArray($effectiveVariant);
        return static::getFieldNameMap()->reverseMapToAlt($result);
    }

    /**
     * Get the schema for the entity's mutation.
     *
     * @return Schema
     */
    public function getMutationSchema(): Schema {
        return static::getSchema(SchemaVariant::Mutable)->withSparse();
    }

    /**
     * Apply partial updates to the entity.
     *
     * Validates the updates against the Mutable variant schema (sparse), maps field
     * names from alt names and sub-property mappings (just like from()), sets the
     * properties on the entity, tracks which canonical fields were updated, and
     * validates the full entity state.
     *
     * @param array $updates The partial update data. Keys can be canonical names,
     *                       alt names, or mapped sub-property paths.
     * @return static
     * @throws ValidationException If the update data is invalid or the resulting entity state is invalid.
     */
    public function update(array $updates): static {
        // Validate against the Mutable schema with sparse validation
        // This handles alt name mapping and sub-property mapping via schema filters
        $schema = $this->getMutationSchema();
        $clean = $schema->validate($updates);
        $schemaProperties = static::getStaticSchemaProperties(SchemaVariant::Mutable);
        $infos = static::getPropertyInfos();

        // Apply validated values with type coercion and track which fields were updated
        foreach ($clean as $name => $value) {
            $info = $infos[$name] ?? throw new \ReflectionException("Property " . static::class . "::\${$name} does not exist");
            $this->setValidatedProperty($info, $value, $schemaProperties, null);
            if (!in_array($name, $this->updatedFields, true)) {
                $this->updatedFields[] = $name;
            }
        }

        // Validate the full entity state
        $this->validate();

        return $this;
    }

    /**
     * Get the fields that were set via update(), as an array.
     *
     * Returns only the properties that were modified through update() calls,
     * with values converted to their array representation (entities become arrays,
     * enums become values, etc.).
     *
     * @param EntityFieldFormat $format The format for field names in the output.
     * @return array
     */
    public function getUpdatedArray(EntityFieldFormat $format = EntityFieldFormat::Canonical): array {
        $result = [];
        foreach ($this->updatedFields as $name) {
            $value = $this->valueToArrayWithVariant($this->{$name}, null);
            $outputName = match ($format) {
                EntityFieldFormat::Canonical => $name,
                EntityFieldFormat::PrimaryAltName => static::convertFieldName($name, EntityFieldFormat::PrimaryAltName),
            };
            $result[$outputName] = $value;
        }
        return $result;
    }

    /**
     * Convert a value to its array representation, propagating the variant to nested entities.
     *
     * @param mixed $value The value to convert.
     * @param \BackedEnum|null $variant The variant to propagate to nested entities.
     * @return mixed
     */
    private function valueToArrayWithVariant(mixed $value, ?\BackedEnum $variant): mixed {
        if ($value instanceof EntityInterface) {
            return $value->toArray($variant);
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof UuidInterface) {
            return $value->toString();
        }
        if ($value instanceof \DateTimeInterface) {
            // Use RFC3339_EXTENDED if there are milliseconds, otherwise RFC3339
            $microseconds = (int) $value->format('u');
            if ($microseconds > 0) {
                return $value->format(\DateTimeInterface::RFC3339_EXTENDED);
            }
            return $value->format(\DateTimeInterface::RFC3339);
        }
        if ($value instanceof \ArrayObject) {
            // Preserve ArrayObject so empty objects serialize to {} not []
            // Recursively process values within the ArrayObject
            $result = new \ArrayObject();
            foreach ($value as $k => $v) {
                $result[$k] = $this->valueToArrayWithVariant($v, $variant);
            }
            return $result;
        }
        if (is_array($value)) {
            return array_map(fn($v): mixed => $this->valueToArrayWithVariant($v, $variant), $value);
        }

        if ($value instanceof \JsonSerializable) {
            return $value->jsonSerialize();
        }
        return $value;
    }

    /**
     * Specify data which should be serialized to JSON.
     *
     * Uses the entity's serializationVariant if set.
     *
     * @return array
     */
    #[\Override]
    #[\ReturnTypeWillChange]
    public function jsonSerialize() {
        return $this->toArray($this->serializationVariant);
    }

    /**
     * Whether an offset exists.
     *
     * Checks if the property exists and is initialized, regardless of schema variants.
     *
     * @param mixed $offset
     * @return bool
     */
    #[\Override]
    #[\ReturnTypeWillChange]
    public function offsetExists($offset) {
        $info = static::getPropertyInfos()[$offset] ?? null;
        if ($info === null || !$info->isPublic) {
            return false;
        }

        // Unlike property_exists(), this leaves out uninitialized typed properties.
        return array_key_exists($offset, get_object_vars($this));
    }

    /**
     * Offset to retrieve.
     *
     * Returns the property value if it exists and is initialized, regardless of schema variants.
     *
     * @param mixed $offset
     * @return mixed
     */
    #[\Override]
    #[\ReturnTypeWillChange]
    public function &offsetGet($offset) {
        if (!$this->offsetExists($offset)) {
            $null = null;
            return $null;
        }
        return $this->{$offset};
    }

    /**
     * Offset to set.
     *
     * Sets the property value if it's a public instance property, regardless of schema variants.
     *
     * @param mixed $offset
     * @param mixed $value
     */
    #[\Override]
    #[\ReturnTypeWillChange]
    public function offsetSet($offset, $value) {
        if (!property_exists(static::class, $offset)) {
            throw new \InvalidArgumentException("Property '$offset' does not exist on " . static::class . ".");
        }

        $info = static::getPropertyInfos()[$offset] ?? null;
        if ($info === null || !$info->isPublic) {
            throw new \InvalidArgumentException("Property '$offset' is not a public instance property.");
        }

        $this->{$offset} = $value;
    }

    /**
     * Offset to unset.
     *
     * @param mixed $offset
     */
    #[\Override]
    #[\ReturnTypeWillChange]
    public function offsetUnset($offset) {
        throw new \BadMethodCallException("Cannot unset properties on an Entity.");
    }
}

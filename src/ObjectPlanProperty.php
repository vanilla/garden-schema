<?php
/**
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Schema;

// Importing these lets PHP compile the calls into opcodes, which matters for code that runs for every value.
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function strlen;

/**
 * Everything the validation loop needs to know about one property of an object schema.
 *
 * @internal
 */
final class ObjectPlanProperty {
    /** Has to go through `Schema::validateField()`. */
    public const KIND_DELEGATE = 0;

    /** No type and no constraints. */
    public const KIND_ANY = 1;

    public const KIND_INTEGER = 2;

    public const KIND_NUMBER = 3;

    public const KIND_BOOLEAN = 4;

    /** A string with nothing but length constraints. */
    public const KIND_STRING = 5;

    public const KIND_DATE_TIME = 6;

    /** A backed enum with string values. */
    public const KIND_STRING_ENUM = 7;

    /** A backed enum with integer values. */
    public const KIND_INTEGER_ENUM = 8;

    /** @var array|Schema The schema node of the property. */
    public readonly array|Schema $node;

    /** @var string The full schema path, which is what filters and validators are registered under. */
    public readonly string $path;

    /** @var string|null The key that filters for the property's format are registered under. */
    public readonly ?string $formatFilterKey;

    /** @var string The property name, escaped for use in a field name. */
    public readonly string $escapedName;

    public readonly int $kind;

    /** @var string|null The `gettype()` of values that are clean as they are, if there is one. */
    public readonly ?string $cleanType;

    public readonly bool $isRequired;

    public readonly bool $isNullable;

    public readonly bool $isReadOnly;

    public readonly bool $isWriteOnly;

    public readonly bool $hasDefault;

    public readonly mixed $default;

    /** @var class-string<\BackedEnum>|null */
    public readonly ?string $enumClass;

    /** @var int The byte length at which `minLength` is certain to be met. */
    public readonly int $safeMinBytes;

    /** @var int The byte length up to which every maximum length is certain to be met. */
    public readonly int $safeMaxBytes;

    /**
     * @param string $name The property name.
     * @param array|Schema $node The schema node of the property.
     * @param string $parentPath The schema path of the object that has the property.
     * @param bool $isRequired Whether the object requires the property.
     */
    public function __construct(string $name, array|Schema $node, string $parentPath, bool $isRequired) {
        $this->node = $node;
        $this->escapedName = Schema::escapeRef($name);
        $this->path = ltrim("$parentPath/properties/{$this->escapedName}", '/');
        $this->isRequired = $isRequired;
        $this->isNullable = !empty($node['nullable']);
        $this->isReadOnly = !empty($node['readOnly']);
        $this->isWriteOnly = !empty($node['writeOnly']);
        $this->hasDefault = is_array($node) ? array_key_exists('default', $node) : isset($node['default']);
        $this->default = $node['default'] ?? null;
        $this->formatFilterKey = isset($node['format']) ? "/format/{$node['format']}" : null;

        $this->kind = $node instanceof Schema ? self::KIND_DELEGATE : self::findKind($node);
        $isEnum = $this->kind === self::KIND_STRING_ENUM || $this->kind === self::KIND_INTEGER_ENUM;
        $this->enumClass = $isEnum ? $node['enumClassName'] : null;

        // A character takes one to four bytes, so byte lengths settle most strings without counting characters.
        $minLength = max(0, $node['minLength'] ?? 0);
        $this->safeMinBytes = $minLength <= 1 ? $minLength : $minLength * 4;
        $maxLength = $node['maxLength'] ?? 0;
        $maxByteLength = $node['maxByteLength'] ?? 0;
        $this->safeMaxBytes = min(
            $maxLength > 0 ? $maxLength : PHP_INT_MAX,
            $maxByteLength > 0 ? $maxByteLength : PHP_INT_MAX,
        );

        $hasLengthLimit = $this->safeMinBytes > 0 || $this->safeMaxBytes < PHP_INT_MAX;
        $this->cleanType = match ($this->kind) {
            self::KIND_INTEGER => 'integer',
            self::KIND_NUMBER => 'double',
            self::KIND_BOOLEAN => 'boolean',
            self::KIND_STRING => $hasLengthLimit ? null : 'string',
            default => null,
        };
    }

    /**
     * Clean a value if that takes nothing more than a quick check.
     *
     * This never reports errors. A value that isn't settled here may still be valid.
     *
     * @param mixed $value
     * @return mixed Returns the clean value, or `Invalid` if the value has to go through `Schema::validateField()`.
     */
    public function tryClean(mixed $value): mixed {
        if ($value === null) {
            return $this->isNullable && $this->kind !== self::KIND_DELEGATE ? null : Invalid::value();
        }

        switch ($this->kind) {
            case self::KIND_STRING:
                $string = is_int($value) || is_float($value) ? (string)$value : $value;
                if (is_string($string)) {
                    $length = strlen($string);
                    if ($length >= $this->safeMinBytes && $length <= $this->safeMaxBytes) {
                        return $string;
                    }
                }
                break;
            case self::KIND_INTEGER:
                $integer = is_int($value) ? $value : filter_var($value, FILTER_VALIDATE_INT);
                if ($integer !== false) {
                    return $integer;
                }
                break;
            case self::KIND_BOOLEAN:
                // An empty string casts to false, but for most properties it means there is no value.
                $boolean = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($boolean !== null && $value !== '') {
                    return $boolean;
                }
                break;
            case self::KIND_NUMBER:
                $number = is_float($value) ? $value : filter_var($value, FILTER_VALIDATE_FLOAT);
                if ($number !== false) {
                    return $number;
                }
                break;
            case self::KIND_DATE_TIME:
                return self::tryCleanDate($value);
            case self::KIND_STRING_ENUM:
            case self::KIND_INTEGER_ENUM:
                $isBackingValue = $this->kind === self::KIND_STRING_ENUM ? is_string($value) : is_int($value);
                $case = $isBackingValue ? $this->enumClass::tryFrom($value) : $value;
                if ($case instanceof $this->enumClass) {
                    return $case;
                }
                break;
            case self::KIND_ANY:
                if ($value !== '') {
                    return $value;
                }
                break;
        }

        return Invalid::value();
    }

    /**
     * Clean a date if it is a datetime or a string that can be parsed.
     *
     * @param mixed $value
     * @return \DateTimeImmutable|Invalid
     */
    private static function tryCleanDate(mixed $value): \DateTimeImmutable|Invalid {
        $isDateString = is_string($value) && $value !== '' && !is_numeric($value);
        if (!$isDateString && !$value instanceof \DateTimeInterface) {
            return Invalid::value();
        }
        try {
            return Schema::createDate($value);
        } catch (\Throwable $ex) {
            return Invalid::value();
        }
    }

    /**
     * Find how the values of a node can be checked.
     *
     * @param array $node
     * @return int One of the `KIND_*` constants.
     */
    private static function findKind(array $node): int {
        foreach (['$ref', 'style', 'discriminator', 'allOf'] as $key) {
            if (!empty($node[$key])) {
                return self::KIND_DELEGATE;
            }
        }

        $type = $node['type'] ?? '';
        if (!empty($node['enumClassName'])) {
            return self::findEnumKind($node['enumClassName'], $type);
        }
        if (!empty($node['enum'])) {
            return self::KIND_DELEGATE;
        }

        $format = $node['format'] ?? '';
        $isNumberConstrained = !empty($node['multipleOf']) || !empty($node['maximum']) || !empty($node['minimum']);

        return match (true) {
            $type === '' => self::KIND_ANY,
            $type === 'boolean' => self::KIND_BOOLEAN,
            $type === 'integer' && $format !== 'timestamp' && !$isNumberConstrained => self::KIND_INTEGER,
            $type === 'number' && !$isNumberConstrained => self::KIND_NUMBER,
            $type === 'string' && $format === 'date-time' => self::KIND_DATE_TIME,
            $type === 'string' && empty($format) && empty($node['pattern']) => self::KIND_STRING,
            default => self::KIND_DELEGATE,
        };
    }

    /**
     * Find how the values of a node with an `enumClassName` can be checked.
     *
     * @param mixed $enumClass The `enumClassName` of the node.
     * @param mixed $type The `type` of the node.
     * @return int One of the `KIND_*` constants.
     */
    private static function findEnumKind(mixed $enumClass, mixed $type): int {
        if (!is_subclass_of($enumClass, \BackedEnum::class) || !in_array($type, ['string', 'integer'], true)) {
            return self::KIND_DELEGATE;
        }
        $backingType = (string)(new \ReflectionEnum($enumClass))->getBackingType();

        return $backingType === 'int' ? self::KIND_INTEGER_ENUM : self::KIND_STRING_ENUM;
    }
}

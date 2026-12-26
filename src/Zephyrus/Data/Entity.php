<?php

declare(strict_types=1);

namespace Zephyrus\Data;

use BackedEnum;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use InvalidArgumentException;
use JsonSerializable;
use PropertyHookType;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use stdClass;
use TypeError;
use ValueError;

/** Base class of an entity hydrated from a database row, each column into the property of the same name. */
abstract class Entity implements JsonSerializable
{
    /** The private slot below: a subclass declaring a public $rawData would shadow it. */
    private const RESERVED_PROPERTY = 'rawData';

    private const COERCIBLE_BUILTINS = ['bool', 'int', 'float', 'string', 'array', 'object'];

    /** A date as PostgreSQL renders it: no named zone, no relative format. */
    private const ISO_DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?)?'
        . '(?:Z|[+-]\d{2}(?::?\d{2}(?::?\d{2})?)?)?$/D';

    private ?stdClass $rawData = null;

    /**
     * Builds an entity from a row, null from a null row; a column with no public or protected property is ignored.
     * Native types are cast with settype(), not validated: 'abc' gives 0 for an int.
     *
     * @throws InvalidArgumentException when a value or a property cannot be hydrated.
     * @throws \TypeError when the row holds null for a property that does not accept it.
     */
    public static function build(?stdClass $row): ?static
    {
        return $row === null ? null : self::fromRow($row);
    }

    private static function fromRow(stdClass $row): static
    {
        $instance = new static();
        $instance->rawData = $row;
        $reflection = new ReflectionClass($instance);

        foreach ($row as $name => $value) {
            if ($name === self::RESERVED_PROPERTY) {
                continue;
            }

            // Not property_exists(), which also reports this class's private slots.
            if (!$reflection->hasProperty($name)) {
                continue;
            }

            $property = $reflection->getProperty($name);
            if ($property->isPrivate() || $property->isStatic()) {
                continue;
            }

            if ($property->isReadOnly() && $property->isInitialized($instance)) {
                throw self::unwritableProperty(
                    $instance,
                    $name,
                    'it is readonly and its constructor already set it. '
                    . 'Leave it unset in the constructor, or drop readonly.'
                );
            }
            if ($property->isPrivateSet()) {
                throw self::unwritableProperty(
                    $instance,
                    $name,
                    'its private(set) visibility keeps Entity from writing it. Use protected(set) instead.'
                );
            }
            if ($property->isVirtual() && !$property->hasHook(PropertyHookType::Set)) {
                throw self::unwritableProperty(
                    $instance,
                    $name,
                    'it is virtual with no set hook. Alias the column in the query, or give the property a set hook.'
                );
            }

            $reflectionType = $property->getType();

            if ($value === null) {
                $instance->$name = null;
                continue;
            }

            if ($reflectionType !== null && !$reflectionType instanceof ReflectionNamedType) {
                throw self::unsupportedType($instance, $name, (string) $reflectionType);
            }

            if ($reflectionType === null) {
                $instance->$name = $value;
                continue;
            }

            $typeName = $reflectionType->getName();

            if ($reflectionType->isBuiltin()) {
                if ($typeName === 'mixed') {
                    $instance->$name = $value;
                } elseif (in_array($typeName, self::COERCIBLE_BUILTINS, true)) {
                    settype($value, $typeName);
                    $instance->$name = $value;
                } else {
                    throw self::unsupportedType($instance, $name, $typeName);
                }
                continue;
            }

            /** @var class-string $className */
            $className = match ($typeName) {
                'self' => $property->getDeclaringClass()->getName(),
                'parent' => ($property->getDeclaringClass()->getParentClass()
                    ?: throw self::unsupportedType($instance, $name, $typeName))->getName(),
                default => $typeName,
            };
            $innerReflection = new ReflectionClass($className);

            if ($className === 'stdClass' || $innerReflection->isSubclassOf(stdClass::class)) {
                $instance->$name = $value;
            } elseif ($innerReflection->isEnum()) {
                if (!$innerReflection->isSubclassOf(BackedEnum::class)) {
                    throw self::unsupportedType($instance, $name, $className);
                }
                try {
                    $instance->$name = $className::from($value);
                } catch (ValueError | TypeError) {
                    // The value is not interpolated: the message reaches logs and error pages.
                    throw new InvalidArgumentException(
                        "Invalid value for enum {$className} on property \${$name}"
                    );
                }
            } elseif ($innerReflection->isSubclassOf(self::class)) {
                if (!$value instanceof stdClass) {
                    throw new InvalidArgumentException(
                        "Invalid value for entity {$className} on property \${$name}"
                    );
                }
                $instance->$name = $className::build($value);
            } elseif ($className === DateTimeImmutable::class || $className === DateTimeInterface::class) {
                $instance->$name = self::parseDate(DateTimeImmutable::class, $className, $name, $value);
            } elseif ($className === DateTime::class) {
                $instance->$name = self::parseDate(DateTime::class, $className, $name, $value);
            } else {
                throw self::unsupportedType($instance, $name, $className);
            }
        }

        return $instance;
    }

    /**
     * @param class-string<DateTimeInterface> $concrete
     */
    private static function parseDate(string $concrete, string $declared, string $name, mixed $value): DateTimeInterface
    {
        if (is_string($value) && preg_match(self::ISO_DATE_PATTERN, $value) === 1) {
            try {
                $date = new $concrete($value);
                $errors = DateTimeImmutable::getLastErrors();
                if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
                    return $date;
                }
            } catch (Exception) {
            }
        }

        // The value is not interpolated: the message reaches logs and error pages.
        throw new InvalidArgumentException("Invalid value for date {$declared} on property \${$name}");
    }

    private static function unwritableProperty(self $instance, string $name, string $reason): InvalidArgumentException
    {
        return new InvalidArgumentException(
            "Cannot hydrate property \${$name} of " . get_debug_type($instance) . ": {$reason}"
        );
    }

    private static function unsupportedType(self $instance, string $name, string $type): InvalidArgumentException
    {
        return new InvalidArgumentException(
            "Cannot hydrate property \${$name} of " . get_debug_type($instance) . ": type {$type} is not supported"
        );
    }

    /**
     * Builds one entity per row, as build() does.
     *
     * @param stdClass[] $rows
     * @return static[]
     */
    public static function buildArray(array $rows): array
    {
        return array_map(self::fromRow(...), $rows);
    }

    public function getRawData(): ?stdClass
    {
        return $this->rawData;
    }

    /**
     * Returns the initialized public instance properties, but those marked #[JsonIgnore] or virtual with no get hook.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $reflection = new ReflectionClass($this);
        $properties = $reflection->getProperties(ReflectionProperty::IS_PUBLIC);
        $data = [];

        foreach ($properties as $property) {
            if ($property->isStatic() || !empty($property->getAttributes(JsonIgnore::class))) {
                continue;
            }

            if (!$property->isInitialized($this)) {
                continue;
            }

            if ($property->isVirtual() && !$property->hasHook(PropertyHookType::Get)) {
                continue;
            }

            $data[$property->getName()] = $property->getValue($this);
        }

        return $data;
    }
}

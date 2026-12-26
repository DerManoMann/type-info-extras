<?php declare(strict_types=1);

namespace Radebatz\TypeInfoExtras;

use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ArrayShapeType;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\IntersectionType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\TemplateType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * `Type::map()` for every supported version of symfony/type-info.
 *
 * symfony/type-info 8.2 maps a type and the types it is made of bottom-up with `Type::map()`.
 * On 8.2 and later this calls it. Below 8.2 it rebuilds union, intersection, nullable, collection,
 * generic, array shape and template types the same way, so the result does not depend on the
 * installed version.
 */
class TypeMapper
{
    protected static ?bool $hasMap = null;

    /**
     * Maps the type and the types it is made of bottom-up with `$mapper`.
     *
     * @param callable(Type): Type $mapper
     */
    public static function map(Type $type, callable $mapper): Type
    {
        if (self::$hasMap ??= (new \ReflectionClass(Type::class))->hasMethod('map')) {
            return $type->map($mapper);
        }

        return match (true) {
            $type instanceof NullableType => self::mapNullable($type, $mapper),
            $type instanceof UnionType => self::mapUnion($type, $mapper),
            $type instanceof IntersectionType => self::mapIntersection($type, $mapper),
            $type instanceof ArrayShapeType => self::mapArrayShape($type, $mapper),
            $type instanceof CollectionType => self::mapCollection($type, $mapper),
            $type instanceof GenericType => self::mapGeneric($type, $mapper),
            $type instanceof TemplateType => self::mapTemplate($type, $mapper),
            default => $mapper($type),
        };
    }

    /**
     * @param callable(Type): Type $mapper
     */
    protected static function mapNullable(NullableType $type, callable $mapper): Type
    {
        $wrapped = self::map($type->getWrappedType(), $mapper);

        return $mapper(match (true) {
            $wrapped === $type->getWrappedType() => $type,
            $wrapped instanceof BuiltinType && TypeIdentifier::NEVER === $wrapped->getTypeIdentifier() => Type::null(),
            default => Type::nullable($wrapped),
        });
    }

    /**
     * @param callable(Type): Type $mapper
     */
    protected static function mapUnion(UnionType $type, callable $mapper): Type
    {
        $types = array_map(static fn (Type $part): Type => self::map($part, $mapper), $type->getTypes());

        if ($types === $type->getTypes()) {
            return $mapper($type);
        }

        // mapped unions are flattened first, so that their duplicates go as well: "?int|int" is "?int"
        $types = self::removeDuplicates(array_merge(...array_map(static fn (Type $part): array => $part instanceof UnionType ? $part->getTypes() : [$part], $types)));

        foreach ($types as $part) {
            if ($part instanceof BuiltinType && TypeIdentifier::MIXED === $part->getTypeIdentifier()) {
                return $mapper($part);
            }
        }

        // "never" adds nothing to a union, "bool" includes "true" and "false", and "object" includes all classes
        $identifiers = array_map(static fn (Type $part): ?TypeIdentifier => $part instanceof BuiltinType ? $part->getTypeIdentifier() : null, $types);
        $hasBool = \in_array(TypeIdentifier::BOOL, $identifiers, true) || (\in_array(TypeIdentifier::TRUE, $identifiers, true) && \in_array(TypeIdentifier::FALSE, $identifiers, true));
        $hasObject = \in_array(TypeIdentifier::OBJECT, $identifiers, true);

        $types = array_values(array_filter($types, static fn (Type $part): bool => match (true) {
            $part instanceof ObjectType => !$hasObject,
            !$part instanceof BuiltinType => true,
            TypeIdentifier::NEVER === $part->getTypeIdentifier() => 1 === \count($types),
            default => !$hasBool || !$part->getTypeIdentifier()->isBool(),
        }));

        if ($hasBool) {
            $types[] = Type::bool();
        }

        return $mapper(1 === \count($types) ? $types[0] : Type::union(...$types));
    }

    /**
     * @param callable(Type): Type $mapper
     */
    protected static function mapIntersection(IntersectionType $type, callable $mapper): Type
    {
        $types = array_map(static fn (Type $part): Type => self::map($part, $mapper), $type->getTypes());

        if ($types === $type->getTypes()) {
            return $mapper($type);
        }

        $types = self::removeDuplicates($types);

        return $mapper(1 === \count($types) ? $types[0] : Type::intersection(...$types));
    }

    /**
     * @param callable(Type): Type $mapper
     */
    protected static function mapArrayShape(ArrayShapeType $type, callable $mapper): Type
    {
        $shape = array_map(static fn (array $item): array => array_replace($item, ['type' => self::map($item['type'], $mapper)]), $type->getShape());
        $extraKeyType = $type->getExtraKeyType() instanceof Type ? self::map($type->getExtraKeyType(), $mapper) : null;
        $extraValueType = $type->getExtraValueType() instanceof Type ? self::map($type->getExtraValueType(), $mapper) : null;

        if ($shape === $type->getShape() && $extraKeyType === $type->getExtraKeyType() && $extraValueType === $type->getExtraValueType()) {
            return $mapper($type);
        }

        return $mapper(new ArrayShapeType($shape, $extraKeyType, $extraValueType, $type->isList()));
    }

    /**
     * @param callable(Type): Type $mapper
     */
    protected static function mapCollection(CollectionType $type, callable $mapper): Type
    {
        $wrapped = self::map($type->getWrappedType(), $mapper);

        if ($wrapped === $type->getWrappedType()) {
            return $mapper($type);
        }

        // the constructor's own type error, as Symfony's `Type::map()` gives
        if (!$wrapped instanceof BuiltinType && !$wrapped instanceof ObjectType && !$wrapped instanceof GenericType) {
            throw new \TypeError(\sprintf('A collection cannot wrap "%s".', $wrapped));
        }

        return $mapper(new CollectionType($wrapped, $type->isList()));
    }

    /**
     * @param callable(Type): Type $mapper
     */
    protected static function mapGeneric(GenericType $type, callable $mapper): Type
    {
        $wrapped = self::map($type->getWrappedType(), $mapper);
        $variableTypes = array_map(static fn (Type $part): Type => self::map($part, $mapper), $type->getVariableTypes());

        if ($wrapped === $type->getWrappedType() && $variableTypes === $type->getVariableTypes()) {
            return $mapper($type);
        }

        // the constructor's own type error, as Symfony's `Type::map()` gives
        if (!$wrapped instanceof BuiltinType && !$wrapped instanceof ObjectType) {
            throw new \TypeError(\sprintf('A generic type cannot wrap "%s".', $wrapped));
        }

        return $mapper(new GenericType($wrapped, ...$variableTypes));
    }

    /**
     * @param callable(Type): Type $mapper
     */
    protected static function mapTemplate(TemplateType $type, callable $mapper): Type
    {
        $bound = self::map($type->getBound(), $mapper);

        return $mapper($bound === $type->getBound() ? $type : new TemplateType($type->getName(), $bound));
    }

    /**
     * Equal types once, compared by structure rather than by instance.
     *
     * @param list<Type> $types
     *
     * @return list<Type>
     */
    protected static function removeDuplicates(array $types): array
    {
        $unique = [];
        $seen = [];
        foreach ($types as $type) {
            $key = (string) $type;
            if (!\in_array($type, $seen[$key] ?? [])) {
                $seen[$key][] = $type;
                $unique[] = $type;
            }
        }

        return $unique;
    }
}

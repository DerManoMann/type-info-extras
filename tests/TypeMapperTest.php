<?php declare(strict_types=1);

namespace Radebatz\TypeInfoExtras\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Radebatz\TypeInfoExtras\Tests\Fixtures\DummyCustomer;
use Radebatz\TypeInfoExtras\Tests\Fixtures\DummyEnvelope;
use Radebatz\TypeInfoExtras\Tests\Fixtures\DummyInterface;
use Radebatz\TypeInfoExtras\Type\Type;
use Radebatz\TypeInfoExtras\TypeMapper;
use Symfony\Component\TypeInfo\Type\ArrayShapeType;
use Symfony\Component\TypeInfo\Type as BaseType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\TemplateType;

/**
 * The same expectations hold on every supported version of symfony/type-info: from 8.2 on they
 * check Symfony's own `Type::map()`, below it this package's.
 */
final class TypeMapperTest extends TestCase
{
    /**
     * @return iterable<string, array{BaseType, BaseType, callable(BaseType): BaseType}>
     */
    public static function mapDataProvider(): iterable
    {
        $customer = Type::object(DummyCustomer::class);
        $bindT = static fn (BaseType $type): BaseType => $type instanceof TemplateType && 'T' === $type->getName() ? Type::object(DummyCustomer::class) : $type;
        $neverT = static fn (BaseType $type): BaseType => $type instanceof TemplateType ? Type::never() : $type;
        $intT = static fn (BaseType $type): BaseType => $type instanceof TemplateType ? Type::int() : $type;
        $t = Type::template('T', Type::mixed());

        yield 'a type of its own' => [$customer, $t, $bindT];
        yield 'nullable' => [Type::nullable($customer), Type::nullable($t), $bindT];
        yield 'nullable never is null' => [Type::null(), Type::nullable($t), $neverT];
        yield 'a list' => [Type::list($customer), Type::list($t), $bindT];
        yield 'a map' => [Type::array($customer, Type::string()), Type::array($t, Type::string()), $bindT];
        yield 'a generic class' => [Type::generic(Type::object(DummyEnvelope::class), $customer), Type::generic(Type::object(DummyEnvelope::class), $t), $bindT];
        yield 'a nested generic class' => [
            Type::generic(Type::object(DummyEnvelope::class), Type::list(Type::generic(Type::object(DummyEnvelope::class), $customer))),
            Type::generic(Type::object(DummyEnvelope::class), Type::list(Type::generic(Type::object(DummyEnvelope::class), $t))),
            $bindT,
        ];
        yield 'an array shape' => [Type::arrayShape(['data' => $customer, 'total' => Type::int()]), Type::arrayShape(['data' => $t, 'total' => Type::int()]), $bindT];
        yield 'a list shape' => [new ArrayShapeType([['type' => $customer, 'optional' => false]], null, null, true), new ArrayShapeType([['type' => $t, 'optional' => false]], null, null, true), $bindT];
        yield 'a union' => [Type::union($customer, Type::string()), Type::union($t, Type::string()), $bindT];
        yield 'a union with a duplicate' => [Type::int(), Type::union($t, Type::int()), $intT];
        yield 'a union with never' => [Type::string(), Type::union($t, Type::string()), $neverT];
        yield 'an intersection' => [
            Type::intersection(Type::generic(Type::object(DummyEnvelope::class), $customer), Type::object(DummyInterface::class)),
            Type::intersection(Type::generic(Type::object(DummyEnvelope::class), $t), Type::object(DummyInterface::class)),
            $bindT,
        ];
        yield 'a template bound' => [Type::template('U', Type::nullable($customer)), Type::template('U', Type::nullable($t)), $bindT];
    }

    /**
     * @param callable(BaseType): BaseType $mapper
     */
    #[DataProvider('mapDataProvider')]
    public function testMap(BaseType $expected, BaseType $type, callable $mapper): void
    {
        $this->assertEquals($expected, TypeMapper::map($type, $mapper));
    }

    public function testMapsBottomUp(): void
    {
        $seen = [];
        TypeMapper::map(Type::nullable(Type::list(Type::int())), static function (BaseType $type) use (&$seen): BaseType {
            $seen[] = (string) $type;

            return $type;
        });

        // how a list is made up differs between versions, so only the order is checked
        $this->assertSame('list<int>|null', end($seen));
        $this->assertLessThan(array_search('list<int>', $seen, true), array_search('int', $seen, true));
    }

    public function testAGenericTypeOverATypeItCannotWrapIsATypeError(): void
    {
        $this->expectException(\TypeError::class);

        TypeMapper::map(Type::generic(Type::object(DummyEnvelope::class), Type::int()), static fn (BaseType $type): BaseType => $type instanceof ObjectType ? Type::nullable($type) : $type);
    }

    public function testKeepsATypeThatDoesNotChange(): void
    {
        $type = Type::generic(Type::object(DummyEnvelope::class), Type::list(Type::int()));

        $this->assertSame($type, TypeMapper::map($type, static fn (BaseType $type): BaseType => $type));
    }
}

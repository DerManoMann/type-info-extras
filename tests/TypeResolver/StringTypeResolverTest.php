<?php declare(strict_types=1);

namespace Radebatz\TypeInfoExtras\Tests\TypeResolver;

use PHPUnit\Framework\Attributes\DataProvider;
use Radebatz\TypeInfoExtras\Tests\Fixtures\DummyBase;
use Radebatz\TypeInfoExtras\Tests\Fixtures\DummyCustomer;
use Radebatz\TypeInfoExtras\Tests\Fixtures\DummyEnvelope;
use Radebatz\TypeInfoExtras\Tests\Fixtures\DummyInterface;
use Radebatz\TypeInfoExtras\Tests\Fixtures\DummyPlainChild;
use Radebatz\TypeInfoExtras\Tests\Fixtures\DummyTrait;
use Radebatz\TypeInfoExtras\Type\ExplicitType;
use Radebatz\TypeInfoExtras\Type\IntRangeType;
use Radebatz\TypeInfoExtras\Type\Type;
use Radebatz\TypeInfoExtras\TypeResolver\StringTypeResolver;
use Symfony\Component\TypeInfo\Exception\InvalidArgumentException;
use Symfony\Component\TypeInfo\Exception\LogicException;
use Symfony\Component\TypeInfo\Exception\UnsupportedException;
use Symfony\Component\TypeInfo\Tests\Fixtures\Dummy;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyBackedEnum;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyWithConstants;
use Symfony\Component\TypeInfo\Tests\TypeResolver\StringTypeResolverTest as BaseTypeResolverTest;
use Symfony\Component\TypeInfo\Type as BaseType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeContext\TypeContext;
use Symfony\Component\TypeInfo\TypeContext\TypeContextFactory;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\TypeInfo\TypeResolver\StringTypeResolver as BaseStringTypeResolver;

use function sprintf;

use const PHP_INT_MAX;
use const PHP_INT_MIN;

final class StringTypeResolverTest extends BaseTypeResolverTest
{
    protected StringTypeResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new StringTypeResolver();
    }

    /**
     * @return iterable<array{BaseType, string, 2?: TypeContext|null}>
     */
    public static function extrasResolveDataProvider(): iterable
    {
        foreach (parent::resolveDataProvider() as $key => $set) {
            $typeName = $set[1];
            if (str_ends_with(strtolower($typeName), '-string')) {
                $set[0] = new ExplicitType(TypeIdentifier::STRING, strtolower($typeName));
            }

            // an enum is no argument a refinement carries, so "enum-string<Foo>" stays the refinement
            if (str_starts_with(strtolower($typeName), 'enum-string<')) {
                $set[0] = new ExplicitType(TypeIdentifier::STRING, 'enum-string');
            }

            $set[0] = match ($typeName) {
                'positive-int' => new IntRangeType(from: 1, to: PHP_INT_MAX, explicitType: $typeName),
                'negative-int' => new IntRangeType(from: PHP_INT_MIN, to: -1, explicitType: $typeName),
                'non-positive-int' => new IntRangeType(from: PHP_INT_MIN, to: 0, explicitType: $typeName),
                'non-negative-int' => new IntRangeType(from: 0, to: PHP_INT_MAX, explicitType: $typeName),
                'non-zero-int' => new UnionType(new IntRangeType(from: PHP_INT_MIN, to: -1), new IntRangeType(from: 1, to: PHP_INT_MAX)),
                'int<0, 100>' => new IntRangeType(from: 0, to: 100),
                // the range stays beside "int", as refinements do in a redundant union
                'positive-int|0|null' => Type::nullable(Type::union(new IntRangeType(from: 1, to: PHP_INT_MAX, explicitType: 'positive-int'), Type::int())),
                default => $set[0],
            };

            yield $key => $set;
        }

        // int range
        yield [Type::intRange(from: 1, explicitType: 'positive-int'), 'positive-int'];
        yield [Type::intRange(from: 0, explicitType: 'non-negative-int'), 'non-negative-int'];
        yield [Type::intRange(to: -1, explicitType: 'negative-int'), 'negative-int'];
        yield [Type::intRange(to: 0, explicitType: 'non-positive-int'), 'non-positive-int'];
        yield [Type::union(Type::intRange(to: -1), Type::intRange(from: 1)), 'non-zero-int'];
        yield [Type::intRange(0, 100), 'int<0, 100>'];
        yield [Type::array(Type::bool(), Type::int()), 'array<positive-int, bool>'];
        yield [Type::array(Type::bool(), Type::int()), 'array<non-zero-int, bool>'];
        yield [Type::array(Type::bool(), Type::union(Type::int(), Type::string())), 'array<positive-int|non-empty-string, bool>'];
        yield [Type::union(Type::intRange(from: 1, explicitType: 'positive-int'), Type::string()), '($flag is true ? positive-int : string)'];
        yield [Type::intRange(from: 1, explicitType: 'positive-int'), 'Positive-Int'];
        yield [Type::union(Type::intRange(to: -1), Type::intRange(from: 1)), 'NON-ZERO-INT'];
        yield [Type::intRange(0, 100), 'Int<0, 100>'];

        // a malformed range is plain "int"
        yield [Type::int(), 'int<0>'];
        yield [Type::int(), 'int<0, 5, 9>'];
        yield [Type::int(), 'int<5, 0>'];
        yield [Type::int(), 'int<0, foo>'];
        yield [Type::int(), 'int<max, 5>'];
        yield [Type::int(), 'int<min, max>'];

        yield [Type::explicit(TypeIdentifier::STRING, 'class-string'), 'class-string'];
        yield [Type::classLike('class-string', Type::object(Dummy::class)), sprintf('class-string<%s>', Dummy::class)];
        yield [Type::explicit(TypeIdentifier::STRING, 'class-string'), 'Class-String'];
        yield [Type::explicit(TypeIdentifier::STRING, 'trait-string'), 'trait-string'];
        yield [Type::classLike('trait-string', Type::object(DummyTrait::class)), sprintf('trait-string<%s>', DummyTrait::class)];
        yield [Type::explicit(TypeIdentifier::STRING, 'interface-string'), 'interface-string'];
        yield [Type::classLike('interface-string', Type::object(DummyInterface::class)), sprintf('interface-string<%s>', DummyInterface::class)];

        // an argument that is not a class is dropped
        $templateContext = new TypeContext(Dummy::class, Dummy::class, templates: ['T' => Type::mixed()]);
        yield [Type::explicit(TypeIdentifier::STRING, 'class-string'), 'class-string<T>', $templateContext];
        yield [Type::explicit(TypeIdentifier::STRING, 'interface-string'), 'interface-string<T>', $templateContext];
        yield [Type::explicit(TypeIdentifier::STRING, 'trait-string'), 'trait-string<T>', $templateContext];
        yield [Type::explicit(TypeIdentifier::STRING, 'class-string'), sprintf('class-string<T|%s>', Dummy::class), $templateContext];
        yield [Type::explicit(TypeIdentifier::STRING, 'class-string'), 'class-string<int>'];

        // a fully qualified name without a type context loses its leading backslash
        yield [Type::object(Dummy::class), '\\' . Dummy::class];
        yield [Type::enum(DummyBackedEnum::class), '\\' . DummyBackedEnum::class];
    }

    #[DataProvider('extrasResolveDataProvider')]
    public function testResolve(BaseType $expectedType, string $string, ?TypeContext $typeContext = null): void
    {
        $this->assertEquals($expectedType, $this->resolver->resolve($string, $typeContext));
    }

    #[DataProvider('extrasResolveDataProvider')]
    public function testResolveStringable(BaseType $expectedType, string $string, ?TypeContext $typeContext = null): void
    {
        $this->assertEquals($expectedType, $this->resolver->resolve(new class ($string) implements \Stringable {
            public function __construct(private string $value)
            {
            }

            public function __toString(): string
            {
                return $this->value;
            }
        }, $typeContext));
    }

    /*
     * The two cases below are already covered by the parent class, but its `$resolver` is a
     * private property typed as the (final) upstream `StringTypeResolver`. Inherited tests
     * therefore read the parent's own slot and assert against the upstream resolver, not this
     * one -- so the ported behaviour they cover would go untested here. Overriding them is the
     * only way to point them at this resolver; both fail if the corresponding guard in
     * `StringTypeResolver` is dropped.
     *
     * Once upstream widens that property to `protected TypeResolverInterface`, the inherited
     * tests exercise this resolver on their own and these two overrides can go.
     */

    /**
     * Upstream has a provider of its own for this, but only from `symfony/type-info` 7.4.20 /
     * 8.1.8 on -- inheriting it makes the suite error out on every older version this package
     * still supports. The cases are the guard's own, so they live here.
     *
     * @return iterable<array{0: string, 1: string}>
     */
    public static function extrasClassKeywordConstantDataProvider(): iterable
    {
        yield ['self::FOO', 'self'];
        yield ['static::FOO_*', 'static'];
        yield ['parent::FOO', 'parent'];
    }

    #[DataProvider('extrasClassKeywordConstantDataProvider')]
    public function testCannotResolveClassKeywordConstantWithoutTypeContext(string $type, string $keyword): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('A "%s" must be provided to resolve "%s".', TypeContext::class, $keyword));

        $this->resolver->resolve($type);
    }

    /**
     * Upstream has providers of its own for these two, but only from `symfony/type-info` 7.4.23 /
     * 8.1.11 on, and the inherited tests would run against the upstream resolver anyway (see above).
     *
     * @return iterable<array{0: string}>
     */
    public static function extrasIntersectionOfNonObjectTypesDataProvider(): iterable
    {
        yield ['array{foo: int}&array{foo: string}'];
        yield ['array{foo: int}&array{bar: string, ...}'];
        yield ['array{foo: int, ...<string, int>}&array{bar: int, ...}'];
        yield ['array{foo: int}&array<string, int>'];
        yield ['int&string'];
        yield [sprintf('%s&array{foo: int}', \DateTime::class)];
        yield [sprintf('int|(%s&array{foo: int})', \DateTime::class)];
        yield ['positive-int&non-empty-string'];
    }

    #[DataProvider('extrasIntersectionOfNonObjectTypesDataProvider')]
    public function testCannotResolveIntersectionOfNonObjectTypes(string $type): void
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve($type);
    }

    /**
     * @return iterable<array{0: string}>
     */
    public static function extrasUnionWithStandaloneTypeDataProvider(): iterable
    {
        yield ['void|int'];
        yield ['never|int'];
        yield ['?void'];
        yield ['?never'];
        yield ['void|positive-int'];
    }

    #[DataProvider('extrasUnionWithStandaloneTypeDataProvider')]
    public function testCannotResolveUnionWithStandaloneType(string $type): void
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve($type);
    }

    public function testRedundantUnionsKeepRefinements(): void
    {
        $this->assertEquals(Type::union(Type::bool(), Type::intRange(from: 1, explicitType: 'positive-int')), $this->resolver->resolve('true|false|positive-int'));
        $this->assertEquals(Type::union(Type::bool(), Type::explicit(TypeIdentifier::STRING, 'non-empty-string')), $this->resolver->resolve('bool|true|non-empty-string'));
        $this->assertEquals(Type::union(Type::intRange(to: -1), Type::intRange(from: 1), Type::null()), $this->resolver->resolve('non-zero-int|null'));
    }

    public function testCannotResolveUnknownConstant(): void
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve(DummyWithConstants::class . '::UNKNOWN');
    }

    /**
     * @return iterable<string, array{BaseType, string}>
     */
    public static function templateTypesDataProvider(): iterable
    {
        yield 'a template' => [Type::object(DummyCustomer::class), 'T'];
        yield 'a nullable template' => [Type::nullable(Type::object(DummyCustomer::class)), '?T'];
        yield 'a list of a template' => [Type::list(Type::object(DummyCustomer::class)), 'list<T>'];
        yield 'two templates' => [Type::array(Type::object(DummyCustomer::class), Type::string()), 'array<K, T>'];
        yield 'a generic class' => [Type::generic(Type::object(DummyEnvelope::class), Type::object(DummyCustomer::class)), '\\' . DummyEnvelope::class . '<T>'];
        yield 'a union' => [Type::union(Type::object(DummyCustomer::class), Type::int()), 'T|int'];
    }

    #[DataProvider('templateTypesDataProvider')]
    public function testResolveWithTemplateTypes(BaseType $expectedType, string $string): void
    {
        $typeContext = (new TypeContextFactory(new BaseStringTypeResolver()))->createFromClassName(DummyEnvelope::class);
        $resolver = $this->resolver->withTemplateTypes(['T' => Type::object(DummyCustomer::class), 'K' => Type::string()]);

        $this->assertEquals($expectedType, $resolver->resolve($string, $typeContext));
    }

    public function testTemplateTypesLeaveTheResolverAsItWas(): void
    {
        $typeContext = (new TypeContextFactory(new BaseStringTypeResolver()))->createFromClassName(DummyEnvelope::class);
        $this->resolver->withTemplateTypes(['T' => Type::int()]);

        $this->assertEquals(Type::template('T', Type::mixed()), $this->resolver->resolve('T', $typeContext));
    }

    public function testTemplateTypesBindOnlyTheirOwnNames(): void
    {
        $typeContext = (new TypeContextFactory(new BaseStringTypeResolver()))->createFromClassName(DummyEnvelope::class);
        $resolver = $this->resolver->withTemplateTypes(['T' => Type::int()]);

        $this->assertEquals(Type::template('K', Type::union(Type::int(), Type::string())), $resolver->resolve('K', $typeContext));
    }

    public function testTemplateTypesBindWhatExtendsGivesAParent(): void
    {
        $typeContext = (new TypeContextFactory(new BaseStringTypeResolver()))->createFromClassName(DummyEnvelope::class, DummyBase::class);
        $resolver = $this->resolver->withTemplateTypes(['T' => Type::object(DummyCustomer::class)]);

        // symfony/type-info reads `@extends` from 8.2 on
        $expected = property_exists(TypeContext::class, 'inheritedTemplateTypes')
            ? Type::list(Type::object(DummyCustomer::class))
            : Type::template('T', Type::mixed());

        $this->assertEquals($expected, $resolver->resolve('T', $typeContext));
    }

    public function testTemplateTypesLeaveAParentsTemplateOfTheSameName(): void
    {
        $typeContext = (new TypeContextFactory(new BaseStringTypeResolver()))->createFromClassName(DummyPlainChild::class, DummyBase::class);
        $resolver = $this->resolver->withTemplateTypes(['T' => Type::object(DummyCustomer::class)]);

        $this->assertEquals(Type::template('T', Type::mixed()), $resolver->resolve('T', $typeContext));
    }

    public function testResolveWithExtraTypeAlias(): void
    {
        $resolver = new StringTypeResolver(null, null, ['CustomAlias' => 'int', 'CustomPair' => 'array{0: CustomAlias, 1: CustomAlias}']);

        $this->assertEquals(Type::int(), $resolver->resolve('CustomAlias'));
        $this->assertEquals(Type::arrayShape([Type::int(), Type::int()]), $resolver->resolve('CustomPair'));
    }

    public function testThrowWhenResolvingRecursiveExtraTypeAlias(): void
    {
        $resolver = new StringTypeResolver(null, null, ['Foo' => 'list<Foo>']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot resolve "Foo" type alias as it is recursive.');

        $resolver->resolve('Foo');
    }
}

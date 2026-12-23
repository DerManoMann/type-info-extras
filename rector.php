<?php declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\AddSeeTestAnnotationRector;

return RectorConfig::configure()
    ->withCache(cacheDirectory: __DIR__ . '/.cache/rector', containerCacheDirectory: __DIR__ . '/vendor')
    ->withSkipPath(__DIR__ . '/tests/Fixtures')
    // a fork of symfony/type-info's, kept close to upstream so changes there can be ported
    ->withSkipPath(__DIR__ . '/src/TypeResolver/StringTypeResolver.php')
    ->withSkip([
        ReadOnlyPropertyRector::class,
        AddSeeTestAnnotationRector::class,
    ])
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        typeDeclarationDocblocks: true,
        privatization: true,
        phpunitCodeQuality: true,
        phpunitNarrowAsserts: true,
        phpunitMockToStub: true,
        rectorPreset: true,
    )
    ->withComposerBased()
    ->withPhpSets();

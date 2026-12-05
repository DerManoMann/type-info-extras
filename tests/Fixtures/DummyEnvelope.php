<?php declare(strict_types=1);

namespace Radebatz\TypeInfoExtras\Tests\Fixtures;

/**
 * @template T
 * @template K of array-key
 *
 * @extends DummyBase<list<T>>
 */
class DummyEnvelope extends DummyBase
{
}

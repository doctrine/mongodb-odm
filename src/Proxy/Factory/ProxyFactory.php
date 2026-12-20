<?php

declare(strict_types=1);

namespace Doctrine\ODM\MongoDB\Proxy\Factory;

use Doctrine\ODM\MongoDB\Mapping\ClassMetadata;

/** @internal */
interface ProxyFactory
{
    /** @param ClassMetadata<object>[] $classes */
    public function generateProxyClasses(array $classes): int;

    /**
     * Gets a reference proxy instance for the entity of the given type and identified by
     * the given identifier.
     *
     * The identifier is expected in its PHP representation.
     *
     * @phpstan-param ClassMetadata<T> $metadata
     *
     * @return T
     *
     * @template T of object
     */
    public function getProxy(ClassMetadata $metadata, mixed $identifier): object;
}

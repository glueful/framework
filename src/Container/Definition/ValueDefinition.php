<?php

declare(strict_types=1);

namespace Glueful\Container\Definition;

use Psr\Container\ContainerInterface;

final class ValueDefinition implements DefinitionInterface
{
    /**
     * @param string $id Service id; accepted for a uniform `new XDefinition($id, ...)` shape, not stored.
     */
    public function __construct( // @phpstan-ignore constructor.unusedParameter ($id: uniform definition signature)
        string $id,
        private mixed $value
    ) {
    }

    public function resolve(ContainerInterface $container): mixed
    {
        return $this->value;
    }

    public function isShared(): bool
    {
        return true;
    }

    public function getValue(): mixed
    {
        return $this->value;
    }
}

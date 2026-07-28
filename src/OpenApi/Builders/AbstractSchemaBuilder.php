<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\Builders;

use App\Support\Scribe\OpenApi\Contracts\SchemaBuilder;
use cebe\openapi\spec\Schema;
use InvalidArgumentException;

/**
 * Base class for schema builders with runtime type checking.
 */
abstract class AbstractSchemaBuilder implements SchemaBuilder
{
    /**
     * @return class-string
     */
    abstract protected function getExpectedType(): string;

    abstract protected function doBuild(string $className): Schema;

    public function build(string $className): Schema
    {
        $expectedType = $this->getExpectedType();

        if (!is_subclass_of($className, $expectedType)) {
            throw new InvalidArgumentException(
                sprintf('%s must implement %s', $className, $expectedType)
            );
        }

        return $this->doBuild($className);
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\Builders;

use App\Support\Scribe\OpenApi\Contracts\SchemaBuilder;
use cebe\openapi\spec\Schema;

/**
 * Context class for Strategy pattern.
 *
 * Maintains a reference to a Strategy object and delegates schema building to it.
 * Does not know about concrete strategies - works only through SchemaBuilder interface.
 */
class SchemaBuilderContext
{
    private ?SchemaBuilder $strategy = null;

    public function setStrategy(SchemaBuilder $strategy): void
    {
        $this->strategy = $strategy;
    }

    /**
     * Execute the current strategy to build a schema.
     *
     * @param class-string $className
     */
    public function executeStrategy(string $className): ?Schema
    {
        if (!$this->strategy instanceof SchemaBuilder) {
            return null;
        }

        return $this->strategy->build($className);
    }
}

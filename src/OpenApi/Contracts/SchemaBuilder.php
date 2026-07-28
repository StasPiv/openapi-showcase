<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\Contracts;

use cebe\openapi\spec\Schema;

/**
 * Strategy interface for building OpenAPI schemas.
 *
 * Builders only construct schemas - they don't register dependencies.
 * SchemaService handles dependency registration by scanning $ref in results.
 */
interface SchemaBuilder
{
    /**
     * Build OpenAPI schema from a class.
     *
     * @param class-string $className
     */
    public function build(string $className): Schema;
}

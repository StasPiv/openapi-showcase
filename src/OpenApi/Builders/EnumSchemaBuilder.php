<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\Builders;

use BackedEnum;
use cebe\openapi\spec\Schema;

/**
 * Builds OpenAPI schema definitions from BackedEnum classes.
 */
class EnumSchemaBuilder extends AbstractSchemaBuilder
{
    protected function getExpectedType(): string
    {
        return BackedEnum::class;
    }

    /**
     * @param class-string<BackedEnum> $className
     */
    protected function doBuild(string $className): Schema
    {
        $values = array_map(
            fn(BackedEnum $case) => $case->value,
            $className::cases()
        );

        $type = isset($values[0]) && is_int($values[0]) ? 'integer' : 'string';

        $schema = new Schema([]);
        $schema->type = $type;
        $schema->enum = $values;

        if (!empty($values[0])) {
            $schema->example = $values[0];
        }

        return $schema;
    }
}

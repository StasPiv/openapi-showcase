<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\Builders;

use App\Rules\Contracts\DocumentableRule;
use App\Rules\Enum;
use BackedEnum;
use cebe\openapi\spec\Schema;

/**
 * Builds OpenAPI schema definitions from DocumentableRule instances.
 *
 * Creates schemas with description and example from the rule.
 * For enum-based rules, also includes enum values.
 */
class DocumentableRuleSchemaBuilder
{
    /**
     * Build schema from DocumentableRule instance.
     */
    public function buildFromInstance(DocumentableRule $rule): Schema
    {
        $schema = new Schema([]);
        $schema->type = $rule->getType();
        $schema->description = $rule->getDescription();
        $schema->example = $rule->getExample();

        // For enum-based rules, add enum values
        if ($rule instanceof Enum) {
            $enumClass = $rule->getEnumClass();
            $values = array_map(
                fn(BackedEnum $case) => $case->value,
                $enumClass::cases()
            );

            $schema->enum = $values;
        }

        return $schema;
    }
}

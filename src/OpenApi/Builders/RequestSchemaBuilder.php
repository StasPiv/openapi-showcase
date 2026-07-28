<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\Builders;

use App\Http\Requests\Contracts\HasValidationRules;
use App\Rules\ArrayOf;
use App\Rules\Contracts\DocumentableRule;
use App\Rules\Enum;
use App\Rules\NestedRequest;
use App\Support\Scribe\OpenApi\ClassMapRegistry;
use BackedEnum;
use cebe\openapi\spec\Reference;
use cebe\openapi\spec\Schema;

use function class_basename;

use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Enum as EnumRule;
use ReflectionClass;

/**
 * Builds OpenAPI schema definitions from HasValidationRules rules().
 *
 * Converts Laravel validation rules to OpenAPI schema format.
 * Registers class mappings for $ref resolution via ClassMapRegistry.
 */
class RequestSchemaBuilder extends AbstractSchemaBuilder
{
    public function __construct(
        private readonly ClassMapRegistry $classMapRegistry,
    ) {}

    protected function getExpectedType(): string
    {
        return HasValidationRules::class;
    }

    /**
     * Get validation rules from a request class.
     *
     * @param class-string<HasValidationRules> $requestClass
     * @return array<string, mixed>
     */
    public function getRulesFromClass(string $requestClass): array
    {
        $request = new $requestClass();

        return $request->rules();
    }

    /**
     * @param class-string<HasValidationRules> $className
     */
    protected function doBuild(string $className): Schema
    {
        $rules = $this->getRulesFromClass($className);

        return $this->buildObjectSchema($rules);
    }

    /**
     * Build schema for object type from validation rules.
     *
     * @param array<string, mixed> $rules
     */
    private function buildObjectSchema(array $rules): Schema
    {
        $properties = [];
        $required = [];

        foreach ($rules as $field => $fieldRules) {
            // Skip nested array item rules (e.g., 'attachments.*')
            if (Str::contains($field, '.*')) {
                continue;
            }

            // Skip nested object fields (e.g., 'basket.items') - handled via NestedRequest/ArrayOf
            if (Str::contains($field, '.')) {
                continue;
            }

            $normalizedRules = $this->normalizeRules($fieldRules);
            $properties[$field] = $this->buildPropertySchema($field, $normalizedRules, $rules);

            if ($this->isRequired($normalizedRules)) {
                $required[] = $field;
            }
        }

        $schema = new Schema([]);
        $schema->type = 'object';
        $schema->properties = $properties;

        if ($required !== []) {
            $schema->required = array_unique($required);
        }

        return $schema;
    }

    /**
     * Build schema for a single property from validation rules.
     *
     * @param array<int, mixed> $rules
     * @param array<string, mixed> $allRules
     */
    private function buildPropertySchema(string $field, array $rules, array $allRules): Schema|Reference
    {
        // Handle NestedRequest rule - nested object with $ref
        $nestedRequestClass = $this->extractNestedRequestClass($rules);
        if ($nestedRequestClass !== null) {
            $schemaName = $this->getNestedRequestSchemaName($nestedRequestClass);
            $this->classMapRegistry->register($schemaName, $nestedRequestClass);

            return new Reference(['$ref' => '#/components/schemas/' . $schemaName]);
        }

        // Handle ArrayOf rule - array of objects with $ref
        $arrayOfClass = $this->extractArrayOfClass($rules);
        if ($arrayOfClass !== null) {
            $schemaName = $this->getNestedRequestSchemaName($arrayOfClass);
            $this->classMapRegistry->register($schemaName, $arrayOfClass);

            $schema = new Schema([]);
            $schema->type = 'array';
            $schema->items = new Reference(['$ref' => '#/components/schemas/' . $schemaName]);

            return $schema;
        }

        // Handle DocumentableRule (including our enum rules) - create schema with $ref
        $documentableRule = $this->extractDocumentableRule($rules);
        if ($documentableRule instanceof DocumentableRule) {
            $schemaName = $documentableRule instanceof Enum
                ? class_basename($documentableRule->getEnumClass())
                : class_basename($documentableRule::class);
            $this->classMapRegistry->registerInstance($schemaName, $documentableRule, $documentableRule->getDescription());

            return new Reference(['$ref' => '#/components/schemas/' . $schemaName]);
        }

        // Handle Laravel's Enum rule (not our custom Enum)
        $enumClass = $this->extractLaravelEnumClass($rules);
        if ($enumClass !== null) {
            $schemaName = class_basename($enumClass);
            $this->classMapRegistry->register($schemaName, $enumClass);

            return new Reference(['$ref' => '#/components/schemas/' . $schemaName]);
        }

        $type = $this->extractType($rules);
        $nullable = $this->isNullable($rules);

        $schema = new Schema([]);
        $schema->type = $type;

        // Handle array with items
        if ($type === 'array') {
            $itemsRuleKey = $field . '.*';
            $itemSchema = new Schema([]);

            if (isset($allRules[$itemsRuleKey])) {
                $itemRules = $this->normalizeRules($allRules[$itemsRuleKey]);
                $itemSchema->type = $this->extractType($itemRules);
            } else {
                $itemSchema->type = 'string';
            }

            $schema->items = $itemSchema;
        }

        // Handle string constraints
        if ($type === 'string') {
            $maxLength = $this->extractMaxLength($rules);
            if ($maxLength !== null) {
                $schema->maxLength = $maxLength;
            }
        }

        // Handle numeric constraints
        if ($type === 'number' || $type === 'integer') {
            $min = $this->extractMin($rules);
            $max = $this->extractMax($rules);

            if ($min !== null) {
                $schema->minimum = $min;
            }
            if ($max !== null) {
                $schema->maximum = $max;
            }
        }

        // Add description from DocumentableRule
        $description = $this->extractDescriptionFromRules($rules);
        if ($description !== null) {
            $schema->description = $description;
        }

        if ($nullable) {
            return $this->wrapNullable($schema);
        }

        return $schema;
    }

    /**
     * Get schema name for nested request.
     *
     * @param class-string<HasValidationRules> $requestClass
     */
    private function getNestedRequestSchemaName(string $requestClass): string
    {
        return class_basename($requestClass);
    }

    /**
     * Normalize rules to array format.
     *
     * @return array<int, mixed>
     */
    private function normalizeRules(mixed $rules): array
    {
        if (is_string($rules)) {
            return explode('|', $rules);
        }

        if (is_array($rules)) {
            return array_values($rules);
        }

        return [$rules];
    }

    /**
     * Extract NestedRequest class from rules.
     *
     * @param array<int, mixed> $rules
     * @return class-string<HasValidationRules>|null
     */
    private function extractNestedRequestClass(array $rules): ?string
    {
        foreach ($rules as $rule) {
            if ($rule instanceof NestedRequest) {
                return $rule->getRequestClass();
            }
        }

        return null;
    }

    /**
     * Extract ArrayOf class from rules.
     *
     * @param array<int, mixed> $rules
     * @return class-string<HasValidationRules>|null
     */
    private function extractArrayOfClass(array $rules): ?string
    {
        foreach ($rules as $rule) {
            if ($rule instanceof ArrayOf) {
                return $rule->getRequestClass();
            }
        }

        return null;
    }

    /**
     * Extract OpenAPI type from validation rules.
     *
     * @param array<int, mixed> $rules
     */
    private function extractType(array $rules): string
    {
        foreach ($rules as $rule) {
            if (is_string($rule)) {
                if ($rule === 'integer' || $rule === 'int') {
                    return 'integer';
                }
                if ($rule === 'numeric' || $rule === 'decimal') {
                    return 'number';
                }
                if ($rule === 'boolean' || $rule === 'bool') {
                    return 'boolean';
                }
                if ($rule === 'array') {
                    return 'array';
                }
                if ($rule === 'string') {
                    return 'string';
                }
            }
        }

        return 'string';
    }

    /**
     * Check if field is required.
     *
     * @param array<int, mixed> $rules
     */
    private function isRequired(array $rules): bool
    {
        return in_array('required', $rules, true);
    }

    /**
     * Check if field is nullable.
     *
     * @param array<int, mixed> $rules
     */
    private function isNullable(array $rules): bool
    {
        return in_array('nullable', $rules, true);
    }

    private function wrapNullable(Schema $inner): Schema
    {
        $nullSchema = new Schema([]);
        $nullSchema->type = 'null';

        $wrapper = new Schema([]);
        $wrapper->oneOf = [$inner, $nullSchema];

        return $wrapper;
    }

    /**
     * Extract max length for string from rules.
     *
     * @param array<int, mixed> $rules
     */
    private function extractMaxLength(array $rules): ?int
    {
        foreach ($rules as $rule) {
            if (is_string($rule) && Str::startsWith($rule, 'max:')) {
                return (int) Str::after($rule, 'max:');
            }
        }

        return null;
    }

    /**
     * Extract minimum value from rules.
     *
     * @param array<int, mixed> $rules
     */
    private function extractMin(array $rules): ?float
    {
        foreach ($rules as $rule) {
            if (is_string($rule) && Str::startsWith($rule, 'min:')) {
                return (float) Str::after($rule, 'min:');
            }
        }

        return null;
    }

    /**
     * Extract maximum value from rules.
     *
     * @param array<int, mixed> $rules
     */
    private function extractMax(array $rules): ?float
    {
        foreach ($rules as $rule) {
            if (is_string($rule) && Str::startsWith($rule, 'max:')) {
                return (float) Str::after($rule, 'max:');
            }
        }

        return null;
    }

    /**
     * Extract description from DocumentableRule.
     *
     * @param array<int, mixed> $rules
     */
    private function extractDescriptionFromRules(array $rules): ?string
    {
        foreach ($rules as $rule) {
            if ($rule instanceof DocumentableRule) {
                return $rule->getDescription();
            }
        }

        return null;
    }

    /**
     * Extract DocumentableRule from rules.
     *
     * @param array<int, mixed> $rules
     */
    private function extractDocumentableRule(array $rules): ?DocumentableRule
    {
        foreach ($rules as $rule) {
            if ($rule instanceof DocumentableRule) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Extract enum class from Laravel's Enum rule.
     *
     * @param array<int, mixed> $rules
     * @return class-string<BackedEnum>|null
     */
    private function extractLaravelEnumClass(array $rules): ?string
    {
        foreach ($rules as $rule) {
            if ($rule instanceof EnumRule) {
                $reflection = new ReflectionClass($rule);
                $property = $reflection->getProperty('type');
                $enumClass = $property->getValue($rule);

                if (is_string($enumClass) && enum_exists($enumClass)) {
                    /** @var class-string<BackedEnum> $enumClass */
                    return $enumClass;
                }
            }
        }

        return null;
    }
}

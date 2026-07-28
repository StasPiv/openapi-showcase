<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\Builders;

use App\Support\Scribe\Attributes\ResponseField;
use App\Support\Scribe\OpenApi\ClassMapRegistry;
use BackedEnum;
use cebe\openapi\spec\Reference;
use cebe\openapi\spec\Schema;

use function class_basename;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayItem;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Type\Type;
use PHPStan\Type\UnionType;
use ReflectionClass;
use Throwable;

/**
 * Builds OpenAPI schema definitions from JsonResource classes.
 *
 * Parses toArray() method structure using PHPStan for type resolution,
 * then enriches with example/description from #[ResponseField] attributes.
 */
class ResourceSchemaBuilder extends AbstractSchemaBuilder
{
    public function __construct(
        private readonly ClassMapRegistry $classMapRegistry,
        private readonly PHPStanTypeResolver $typeResolver,
    ) {}

    protected function getExpectedType(): string
    {
        return JsonResource::class;
    }

    /**
     * @param class-string<JsonResource> $className
     */
    protected function doBuild(string $className): Schema
    {
        // Get structure from toArray() parsing
        $toArrayFields = $this->parseToArray($className);

        // Get example/description from #[ResponseField] attributes
        $metadataFields = $this->getFieldsFromAttributes($className);

        // Merge: toArray provides structure/type, attributes provide example/description
        $mergedFields = $this->mergeFields($toArrayFields, $metadataFields);

        return $this->buildObjectSchema($mergedFields);
    }

    /**
     * Parse toArray() method of JsonResource to extract field structure.
     *
     * @param class-string<JsonResource> $resourceClass
     * @return array<string, array<string, mixed>>
     */
    private function parseToArray(string $resourceClass): array
    {
        try {
            $reflection = new ReflectionClass($resourceClass);
            $fileName = $reflection->getFileName();

            if ($fileName === false || !file_exists($fileName)) {
                return [];
            }

            // Parse file with PHPStan scopes
            $stmts = $this->typeResolver->parseFile($fileName);

            if ($stmts === []) {
                return [];
            }

            $nodeFinder = $this->typeResolver->getNodeFinder();
            $shortClassName = $reflection->getShortName();

            // Find the specific class node
            /** @var Class_|null $classNode */
            $classNode = $nodeFinder->findFirst($stmts, function ($node) use ($shortClassName) {
                return $node instanceof Class_
                    && $node->name instanceof Identifier
                    && $node->name->toString() === $shortClassName;
            });

            if ($classNode === null) {
                return [];
            }

            // Find toArray method within this class
            /** @var ClassMethod|null $toArrayMethod */
            $toArrayMethod = $nodeFinder->findFirst($classNode, function ($node) {
                return $node instanceof ClassMethod && $node->name->toString() === 'toArray';
            });

            if ($toArrayMethod === null) {
                return [];
            }

            $returnArray = $this->findReturnArray($toArrayMethod);

            if (!$returnArray instanceof Array_) {
                return [];
            }

            return $this->parseArrayItems($returnArray);
        } catch (Throwable) {
            return [];
        }
    }

    private function findReturnArray(ClassMethod $method): ?Array_
    {
        $nodeFinder = $this->typeResolver->getNodeFinder();

        /** @var Return_|null $return */
        $return = $nodeFinder->findFirst($method, fn($node) => $node instanceof Return_);

        if ($return === null || !$return->expr instanceof Array_) {
            return null;
        }

        return $return->expr;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function parseArrayItems(Array_ $array): array
    {
        $fields = [];

        foreach ($array->items as $item) {
            if (!$item instanceof ArrayItem) {
                continue;
            }
            if (!$item->key instanceof Expr) {
                continue;
            }
            $key = $this->extractKey($item->key);

            if ($key === null) {
                continue;
            }

            $fields[$key] = $this->parseValue($item->value);
        }

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseValue(Expr $value): array
    {
        // $this->property ? Resource::make($this->property) : null
        if ($value instanceof Ternary) {
            return $this->parseTernary($value);
        }

        // Resource::make($this->relation) or Resource::collection()
        if ($value instanceof StaticCall) {
            return $this->parseStaticCall($value);
        }

        // $this->property - get type from PHPStan
        if ($value instanceof PropertyFetch) {
            return $this->parsePropertyFetch($value);
        }

        // Any other expression - get type from PHPStan
        return $this->parseExpressionType($value);
    }

    /**
     * Parse ternary expressions like: $this->property ? Resource::make($this->property) : null
     *
     * @return array<string, mixed>
     */
    private function parseTernary(Ternary $ternary): array
    {
        // Parse the "if" branch (truthy value)
        // For shortened ternary (?:), the if branch is null, use cond instead
        $ifBranch = $ternary->if ?? $ternary->cond;

        $result = $this->parseValue($ifBranch);

        // Mark as nullable since the else branch typically returns null
        $result['nullable'] = true;

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseStaticCall(StaticCall $call): array
    {
        if (!$call->class instanceof Name || !$call->name instanceof Identifier) {
            return ['type' => 'string'];
        }

        $methodName = $call->name->toString();

        // For make()/collection() calls, get class name from AST node
        // PHPStan returns AnonymousResourceCollection for ::collection()
        if (in_array($methodName, ['make', 'collection'], true)) {
            $className = $this->resolveClassName($call->class);

            if ($className !== null && is_subclass_of($className, JsonResource::class)) {
                $this->classMapRegistry->register(class_basename($className), $className);

                if ($methodName === 'collection') {
                    return [
                        'type' => 'array',
                        'resource' => $className,
                    ];
                }

                $nullable = $this->isStaticCallArgumentNullable($call);

                return [
                    'type' => 'object',
                    'resource' => $className,
                    'nullable' => $nullable,
                ];
            }
        }

        return ['type' => 'string'];
    }

    /**
     * Resolve fully qualified class name from AST Name node.
     *
     * @return class-string|null
     */
    private function resolveClassName(Name $name): ?string
    {
        // Try resolved name attribute (set by NameResolver visitor)
        $resolvedName = $name->getAttribute('resolvedName');

        $className = $resolvedName instanceof Name ? $resolvedName->toString() : $name->toString();

        if (class_exists($className)) {
            /** @var class-string $className */
            return $className;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function parsePropertyFetch(PropertyFetch $fetch): array
    {
        return $this->parseExpressionType($fetch);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseExpressionType(Expr $expr): array
    {
        $type = $this->typeResolver->getType($expr);

        return $this->convertPHPStanTypeToField($type);
    }

    /**
     * @return array<string, mixed>
     */
    private function convertPHPStanTypeToField(Type $type): array
    {
        // Handle union types (nullable)
        if ($type instanceof UnionType) {
            $hasNull = false;
            $nonNullType = null;

            foreach ($type->getTypes() as $innerType) {
                if ($innerType->isNull()->yes()) {
                    $hasNull = true;
                } else {
                    $nonNullType = $innerType;
                }
            }

            if ($nonNullType !== null) {
                $result = $this->convertPHPStanTypeToField($nonNullType);

                if ($hasNull && isset($result['type']) && is_string($result['type'])) {
                    $result['type'] .= '|null';
                }

                return $result;
            }
        }

        // Check if it's an object type (enum or other)
        if ($type->isObject()->yes()) {
            $classNames = $type->getObjectClassNames();

            if ($classNames !== []) {
                $className = $classNames[0];

                // Check if it's an enum
                if (enum_exists($className) && is_subclass_of($className, BackedEnum::class)) {
                    $this->classMapRegistry->register(class_basename($className), $className);

                    return [
                        'type' => 'string',
                        'enum' => $className,
                    ];
                }

                // Check for __toString objects
                if (method_exists($className, '__toString')) {
                    return ['type' => 'string'];
                }
            }

            // Other objects
            return ['type' => 'object'];
        }

        // Scalar types using PHPStan API
        if ($type->isInteger()->yes()) {
            return ['type' => 'integer'];
        }

        if ($type->isFloat()->yes()) {
            return ['type' => 'number'];
        }

        if ($type->isBoolean()->yes()) {
            return ['type' => 'boolean'];
        }

        if ($type->isString()->yes()) {
            return ['type' => 'string'];
        }

        // Default to string
        return ['type' => 'string'];
    }

    private function wrapNullable(Schema|Reference $inner): Schema
    {
        $nullSchema = new Schema([]);
        $nullSchema->type = 'null';

        $wrapper = new Schema([]);
        $wrapper->oneOf = [$inner, $nullSchema];

        return $wrapper;
    }

    private function isStaticCallArgumentNullable(StaticCall $call): bool
    {
        $firstArg = $call->args[0] ?? null;

        if (!$firstArg instanceof Arg) {
            return false;
        }

        $arg = $firstArg->value;
        $type = $this->typeResolver->getType($arg);

        if (!$type instanceof UnionType) {
            return false;
        }

        foreach ($type->getTypes() as $innerType) {
            if ($innerType->isNull()->yes()) {
                return true;
            }
        }

        return false;
    }

    private function extractKey(mixed $key): ?string
    {
        if ($key instanceof String_) {
            return $key->value;
        }

        return null;
    }

    /**
     * Get metadata (example/description) from #[ResponseField] attributes.
     *
     * @param class-string<JsonResource> $resourceClass
     * @return array<string, array<string, mixed>>
     */
    private function getFieldsFromAttributes(string $resourceClass): array
    {
        $reflection = new ReflectionClass($resourceClass);
        $attributes = $reflection->getAttributes(ResponseField::class);

        if ($attributes === []) {
            return [];
        }

        $fields = [];

        foreach ($attributes as $attribute) {
            /** @var ResponseField $responseField */
            $responseField = $attribute->newInstance();

            $field = [];

            if ($responseField->example !== null) {
                $field['example'] = $responseField->example;
            }

            if ($responseField->description !== null) {
                $field['description'] = $responseField->description;
            }

            if ($field !== []) {
                $fields[$responseField->name] = $field;
            }
        }

        return $fields;
    }

    /**
     * Merge toArray structure with responseFields metadata.
     *
     * @param array<string, array<string, mixed>> $toArrayFields
     * @param array<string, array<string, mixed>> $responseFields
     * @return array<string, array<string, mixed>>
     */
    private function mergeFields(array $toArrayFields, array $responseFields): array
    {
        $merged = [];

        foreach ($toArrayFields as $key => $toArrayField) {
            $responseField = $responseFields[$key] ?? [];

            // Start with toArray structure
            $merged[$key] = $toArrayField;

            // Add example from responseFields if present
            if (isset($responseField['example'])) {
                $merged[$key]['example'] = $responseField['example'];
            }

            // Add description from responseFields if present
            if (isset($responseField['description'])) {
                $merged[$key]['description'] = $responseField['description'];
            }
        }

        return $merged;
    }

    /**
     * Build schema for object type from response fields.
     *
     * @param array<string, array<string, mixed>> $fields
     */
    private function buildObjectSchema(array $fields): Schema
    {
        $properties = [];
        $required = [];

        foreach ($fields as $key => $field) {
            if ($this->isNestedField($key)) {
                continue;
            }

            $properties[$key] = $this->buildPropertySchema($field);

            if ($this->isRequired($field)) {
                $required[] = $key;
            }
        }

        $schema = new Schema([]);
        $schema->type = 'object';
        $schema->properties = $properties;

        if ($required !== []) {
            $schema->required = $required;
        }

        return $schema;
    }

    /**
     * Build schema for a single property.
     *
     * @param array<string, mixed> $field
     */
    private function buildPropertySchema(array $field): Schema|Reference
    {
        // Handle enum reference
        $enumClass = $this->extractEnumClass($field);
        if ($enumClass !== null) {
            $schemaName = class_basename($enumClass);
            $this->classMapRegistry->register($schemaName, $enumClass);

            return new Reference(['$ref' => '#/components/schemas/' . $schemaName]);
        }

        $type = $field['type'] ?? 'string';
        assert(is_string($type));
        $openApiType = $this->convertToOpenApiType($type);

        // Handle array with nested resource reference
        if ($openApiType['type'] === 'array') {
            $nestedResourceClass = $this->extractNestedResourceClass($field);
            if ($nestedResourceClass !== null) {
                $schemaName = class_basename($nestedResourceClass);
                $this->classMapRegistry->register($schemaName, $nestedResourceClass);

                $schema = new Schema([]);
                $schema->type = 'array';
                $schema->items = new Reference(['$ref' => '#/components/schemas/' . $schemaName]);

                if (isset($field['description']) && is_string($field['description'])) {
                    $schema->description = $field['description'];
                }

                return $schema;
            }
        }

        // Handle single nested resource reference (type: object)
        $resourceClass = $this->extractResourceRef($field);
        if ($resourceClass !== null && $openApiType['type'] === 'object') {
            $schemaName = class_basename($resourceClass);
            $this->classMapRegistry->register($schemaName, $resourceClass);

            $ref = new Reference(['$ref' => '#/components/schemas/' . $schemaName]);

            if (!empty($field['nullable'])) {
                $wrapper = $this->wrapNullable($ref);

                if (isset($field['description']) && is_string($field['description'])) {
                    $wrapper->description = $field['description'];
                }

                return $wrapper;
            }

            return $ref;
        }

        $schema = new Schema([]);
        $schema->type = $openApiType['type'];

        if (isset($openApiType['format'])) {
            $schema->format = $openApiType['format'];
        }

        if (isset($field['description']) && is_string($field['description'])) {
            $schema->description = $field['description'];
        }

        if (isset($field['example'])) {
            $schema->example = $this->normalizeExample($field['example']);
        }

        if ($openApiType['nullable']) {
            return $this->wrapNullable($schema);
        }

        return $schema;
    }

    /**
     * Extract enum class from a response field definition.
     *
     * @param array<string, mixed> $field
     * @return class-string<BackedEnum>|null
     */
    private function extractEnumClass(array $field): ?string
    {
        if (!isset($field['enum'])) {
            return null;
        }

        $enumClass = $field['enum'];

        if (!is_string($enumClass) || !enum_exists($enumClass) || !is_subclass_of($enumClass, BackedEnum::class)) {
            return null;
        }

        /** @var class-string<BackedEnum> $enumClass */
        return $enumClass;
    }

    /**
     * Extract nested resource class from a response field definition (for arrays).
     *
     * @param array<string, mixed> $field
     * @return class-string<JsonResource>|null
     */
    private function extractNestedResourceClass(array $field): ?string
    {
        $itemsClass = $field['resource'] ?? null;

        if ($itemsClass === null) {
            return null;
        }

        if (!is_string($itemsClass) || !is_subclass_of($itemsClass, JsonResource::class)) {
            return null;
        }

        /** @var class-string<JsonResource> $itemsClass */
        return $itemsClass;
    }

    /**
     * Extract single resource reference from a response field definition.
     *
     * @param array<string, mixed> $field
     * @return class-string<JsonResource>|null
     */
    private function extractResourceRef(array $field): ?string
    {
        if (!isset($field['resource'])) {
            return null;
        }

        $resourceClass = $field['resource'];

        if (!is_string($resourceClass) || !is_subclass_of($resourceClass, JsonResource::class)) {
            return null;
        }

        /** @var class-string<JsonResource> $resourceClass */
        return $resourceClass;
    }

    /**
     * Convert PHP type to OpenAPI type.
     *
     * @return array{type: string, format?: string, nullable: bool}
     */
    private function convertToOpenApiType(string $phpType): array
    {
        $nullable = Str::contains($phpType, '|null') || Str::contains($phpType, 'null|');
        $type = str_replace(['|null', 'null|'], '', $phpType);

        return match ($type) {
            'int', 'integer' => ['type' => 'integer', 'nullable' => $nullable],
            'float', 'double', 'number' => ['type' => 'number', 'format' => 'double', 'nullable' => $nullable],
            'bool', 'boolean' => ['type' => 'boolean', 'nullable' => $nullable],
            'array' => ['type' => 'array', 'nullable' => $nullable],
            'object' => ['type' => 'object', 'nullable' => $nullable],
            default => ['type' => 'string', 'nullable' => $nullable],
        };
    }

    /**
     * Check if field key represents a nested field (e.g., "transitions.*").
     */
    private function isNestedField(string $key): bool
    {
        return Str::contains($key, '.');
    }

    /**
     * Check if field is required.
     *
     * @param array<string, mixed> $field
     */
    private function isRequired(array $field): bool
    {
        if (isset($field['nullable']) && $field['nullable'] === true) {
            return false;
        }

        $type = $field['type'] ?? 'string';
        assert(is_string($type));

        return !Str::contains($type, 'null');
    }

    /**
     * Normalize example value for OpenAPI.
     */
    private function normalizeExample(mixed $example): mixed
    {
        if ($example instanceof BackedEnum) {
            return $example->value;
        }

        return $example;
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi;

use App\Http\Requests\PaginatedRequest;
use App\Rules\Contracts\DocumentableRule;
use App\Support\Scribe\Attributes\Responses\Common\ValidationErrorResponse;
use App\Support\Scribe\OpenApi\Builders\DocumentableRuleSchemaBuilder;
use App\Support\Scribe\OpenApi\Builders\EnumSchemaBuilder;
use App\Support\Scribe\OpenApi\Builders\RequestSchemaBuilder;
use App\Support\Scribe\OpenApi\Builders\ResourceSchemaBuilder;
use App\Support\Scribe\OpenApi\Builders\SchemaBuilderContext;
use App\Support\Scribe\OpenApi\Contracts\SchemaBuilder;
use App\Support\TestData\SeededExamples;
use BackedEnum;
use cebe\openapi\spec\Components;
use cebe\openapi\spec\Parameter;
use cebe\openapi\spec\Reference;
use cebe\openapi\spec\Response;
use cebe\openapi\spec\Schema;

use function class_basename;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Resources\Json\JsonResource;
use Knuckles\Scribe\Attributes\Response as ScribeResponse;

/**
 * Client in Strategy pattern - selects appropriate SchemaBuilder and delegates to Context.
 *
 * Responsible for:
 * - Resolving which strategy (SchemaBuilder) to use for a given class
 * - Delegating schema building to SchemaBuilderContext
 * - Managing OpenAPI components (schemas, parameters, responses)
 * - Scanning $ref in schemas and registering dependencies recursively
 */
class SchemaService
{
    private Components $components;

    /** @var array<string, true> */
    private array $usedSchemas = [];

    private bool $paginationParametersRegistered = false;

    public function __construct(
        private readonly SchemaBuilderContext $context,
        private readonly ClassMapRegistry $classMapRegistry,
        private readonly ResourceSchemaBuilder $resourceBuilder,
        private readonly RequestSchemaBuilder $requestBuilder,
        private readonly EnumSchemaBuilder $enumBuilder,
        private readonly DocumentableRuleSchemaBuilder $documentableRuleBuilder,
    ) {
        $this->components = new Components([]);
    }

    /**
     * Ensure a schema exists for the given class, creating it lazily if needed.
     *
     * @param class-string $className
     */
    public function ensureSchema(string $className): bool
    {
        $schemaName = class_basename($className);

        if ($this->hasSchema($schemaName)) {
            // Update description if it was registered later
            $this->applyDescriptionIfMissing($schemaName);

            return true;
        }

        // Check if we have a registered instance (for DocumentableRule)
        $instance = $this->classMapRegistry->getInstance($schemaName);
        if ($instance instanceof DocumentableRule) {
            $schema = $this->documentableRuleBuilder->buildFromInstance($instance);
            $this->addSchema($schemaName, $schema);
            $this->registerDependencies($schema);

            return true;
        }

        $strategy = $this->resolveStrategy($className);

        if (!$strategy instanceof SchemaBuilder) {
            return false;
        }

        // Register class mapping for dependency resolution
        $this->classMapRegistry->register($schemaName, $className);

        $this->context->setStrategy($strategy);
        $schema = $this->context->executeStrategy($className);

        if ($schema instanceof Schema) {
            // Add description from registry if available (e.g., for enums)
            $description = $this->classMapRegistry->getDescription($schemaName);
            if ($description !== null && $schema->description === null) {
                $schema->description = $description;
            }

            $this->addSchema($schemaName, $schema);
            $this->registerDependencies($schema);
        }

        return $this->hasSchema($schemaName);
    }

    /**
     * Ensure pagination parameters are registered (lazy, once).
     */
    public function ensurePaginationParameters(): void
    {
        if ($this->paginationParametersRegistered) {
            return;
        }

        $schema = $this->requestBuilder->build(PaginatedRequest::class);
        $properties = $schema->properties ?? [];

        foreach ($properties as $name => $property) {
            $this->addParameter($name, [
                'in' => 'query',
                'name' => $name,
                'required' => false,
                'schema' => $property,
            ]);
        }

        $this->paginationParametersRegistered = true;
    }

    /**
     * Ensure an error response exists for the given Response attribute class.
     *
     * Creates both a schema and a response component. The response references the schema,
     * allowing oneOf to reference schemas directly.
     *
     * @param class-string<ScribeResponse> $responseClass
     */
    public function ensureErrorResponse(string $responseClass): bool
    {
        $name = class_basename($responseClass);

        if ($this->hasResponse($name)) {
            return true;
        }

        $attribute = new $responseClass();

        $content = is_string($attribute->content)
            ? json_decode($attribute->content, true, 512, JSON_THROW_ON_ERROR)
            : $attribute->content;

        /** @var array<string, mixed> $content */
        $errorSchema = $this->buildErrorSchema($responseClass, $content);
        $this->addSchema($name, $errorSchema);
        $this->markSchemaUsed($name);

        // Create response that references the schema
        $this->addResponse($name, [
            'description' => $attribute->description ?? '',
            'content' => [
                'application/json' => [
                    'schema' => ['$ref' => '#/components/schemas/' . $name],
                    'example' => $content,
                ],
            ],
        ]);

        return true;
    }

    /**
     * Build error schema based on response type.
     *
     * @param class-string $responseClass
     * @param array<string, mixed> $content
     */
    private function buildErrorSchema(string $responseClass, array $content): Schema
    {
        if ($responseClass === ValidationErrorResponse::class) {
            return $this->buildValidationErrorSchema($content);
        }

        return $this->buildStandardErrorSchema($content);
    }

    /**
     * Build schema for validation errors: {message: string, errors: {field: [messages]}}.
     *
     * @param array<string, mixed> $content
     */
    private function buildValidationErrorSchema(array $content): Schema
    {
        $messageField = new Schema([]);
        $messageField->type = 'string';

        $errorMessagesArray = new Schema([]);
        $errorMessagesArray->type = 'array';
        $errorMessagesArray->items = new Schema(['type' => 'string']);

        $errorsField = new Schema([]);
        $errorsField->type = 'object';
        $errorsField->additionalProperties = $errorMessagesArray;

        $schema = new Schema([]);
        $schema->type = 'object';
        $schema->properties = [
            'message' => $messageField,
            'errors' => $errorsField,
        ];
        $schema->example = $content;

        return $schema;
    }

    private const string BASE_ERROR_SCHEMA_NAME = 'BaseError';

    /**
     * Build standard error schema using allOf with BaseError reference.
     *
     * @param array<string, mixed> $content
     */
    private function buildStandardErrorSchema(array $content): Schema
    {
        $this->ensureBaseErrorSchema();

        $schema = new Schema([]);
        $schema->allOf = [
            new Reference(['$ref' => '#/components/schemas/' . self::BASE_ERROR_SCHEMA_NAME]),
        ];
        $schema->example = $content;

        return $schema;
    }

    /**
     * Ensure BaseError schema exists, creating it lazily if needed.
     */
    private function ensureBaseErrorSchema(): void
    {
        if ($this->hasSchema(self::BASE_ERROR_SCHEMA_NAME)) {
            return;
        }

        $errorField = new Schema([]);
        $errorField->type = 'string';

        $messageField = new Schema([]);
        $messageField->type = 'string';

        $schema = new Schema([]);
        $schema->type = 'object';
        $schema->properties = [
            'error' => $errorField,
            'message' => $messageField,
        ];

        $this->addSchema(self::BASE_ERROR_SCHEMA_NAME, $schema);
        $this->markSchemaUsed(self::BASE_ERROR_SCHEMA_NAME);
    }

    /**
     * Ensure a URL parameter is registered for a route model binding.
     *
     * @param string $paramName The URL parameter name (e.g., "merchantId")
     * @param string $modelName The model class basename (e.g., "Merchant")
     */
    public function ensureModelUrlParameter(string $paramName, string $modelName): void
    {
        if ($this->hasParameter($paramName)) {
            return;
        }

        $schema = new Schema([]);
        $schema->type = 'string';

        if (str_ends_with($paramName, 'Id')) {
            $schema->format = 'uuid';
        }

        $param = new Parameter([
            'name' => $paramName,
            'in' => 'path',
            'required' => true,
            'description' => 'ID of the ' . $modelName,
            'schema' => $schema,
            'example' => $this->getSeededExampleForModel($modelName),
        ]);

        $parameters = $this->components->parameters ?? [];
        $parameters[$paramName] = $param;
        $this->components->parameters = $parameters;
    }

    private function getSeededExampleForModel(string $modelName): string
    {
        return match ($modelName) {
            'Merchant' => SeededExamples::MERCHANT_UUID,
            'SaleProfile' => SeededExamples::SALE_PROFILE_UUID,
            'Purchase' => SeededExamples::PURCHASE_UUID,
            'Dispute' => SeededExamples::DISPUTE_UUID,
            'ConsumerEvaluationRequest' => SeededExamples::EVALUATION_UUID,
            default => '00000000-0000-0000-0000-000000000000',
        };
    }

    /**
     * Ensure a 404 Not Found response exists for the given model name.
     *
     * Creates both a schema and a response component dynamically.
     * Used by RouteModelBindingPipe to generate 404 responses for route model binding.
     *
     * @return string The schema name (e.g., "PurchaseNotFound")
     */
    public function ensureNotFoundResponse(string $modelName): string
    {
        $schemaName = $modelName . 'NotFound';
        $message = $modelName . ' not found';

        if ($this->hasSchema($schemaName)) {
            return $schemaName;
        }

        $content = [
            'error' => 'Not Found',
            'message' => $message,
        ];

        $schema = $this->buildStandardErrorSchema($content);
        $this->addSchema($schemaName, $schema);
        $this->markSchemaUsed($schemaName);

        $this->addResponse($schemaName, [
            'description' => $message,
            'content' => [
                'application/json' => [
                    'schema' => ['$ref' => '#/components/schemas/' . $schemaName],
                    'example' => $content,
                ],
            ],
        ]);

        return $schemaName;
    }

    /**
     * Ensure an error response exists for the given status code and message.
     *
     * Creates both a schema and a response component dynamically.
     * Used by MiddlewareAbortsPipe to generate error responses from abort calls.
     *
     * @return string The schema name (e.g., "ForbiddenActionIsForbidden")
     */
    public function ensureErrorResponseByMessage(int $status, string $message): string
    {
        $errorName = $this->getErrorNameByStatus($status);
        $schemaName = $this->generateSchemaNameFromMessage($errorName, $message);

        if ($this->hasSchema($schemaName)) {
            return $schemaName;
        }

        $content = [
            'error' => $errorName,
            'message' => $message,
        ];

        $schema = $this->buildStandardErrorSchema($content);
        $this->addSchema($schemaName, $schema);
        $this->markSchemaUsed($schemaName);

        $this->addResponse($schemaName, [
            'description' => $message,
            'content' => [
                'application/json' => [
                    'schema' => ['$ref' => '#/components/schemas/' . $schemaName],
                    'example' => $content,
                ],
            ],
        ]);

        return $schemaName;
    }

    private function getErrorNameByStatus(int $status): string
    {
        return match ($status) {
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            409 => 'Conflict',
            422 => 'Unprocessable Entity',
            500 => 'Internal Server Error',
            default => 'Error',
        };
    }

    private function generateSchemaNameFromMessage(string $errorName, string $message): string
    {
        // Convert message to PascalCase schema name
        // "Cannot create while refund active." -> "CannotCreateWhileRefundActive"
        $words = preg_replace('/[^a-zA-Z0-9\s]/', '', $message);
        $words = ucwords((string) $words);
        $suffix = str_replace(' ', '', $words);

        // Limit length and ensure uniqueness
        $suffix = substr($suffix, 0, 50);

        return str_replace(' ', '', $errorName) . $suffix;
    }

    public function markSchemaUsed(string $name): void
    {
        $this->usedSchemas[$name] = true;
    }

    /**
     * Register a schema directly (used by ToArrayResponsePipe).
     */
    public function registerSchema(string $name, Schema $schema): void
    {
        if ($this->hasSchema($name)) {
            return;
        }

        $this->addSchema($name, $schema);
        $this->registerDependencies($schema);
    }

    public function hasSchema(string $name): bool
    {
        $schemas = $this->components->schemas ?? [];

        return isset($schemas[$name]);
    }

    public function hasParameter(string $name): bool
    {
        $parameters = $this->components->parameters ?? [];

        return isset($parameters[$name]);
    }

    public function hasResponse(string $name): bool
    {
        $responses = $this->components->responses ?? [];

        return isset($responses[$name]);
    }

    public function getComponents(): Components
    {
        return $this->components;
    }

    private function addSchema(string $name, Schema $schema): void
    {
        $schemas = $this->components->schemas ?? [];
        $schemas[$name] = $schema;
        $this->components->schemas = $schemas;
    }

    /**
     * Apply all pending descriptions from registry to existing schemas.
     */
    private function applyAllPendingDescriptions(): void
    {
        /** @var array<string, Schema> $schemas */
        $schemas = $this->components->schemas ?? [];

        foreach (array_keys($schemas) as $schemaName) {
            $this->applyDescriptionIfMissing($schemaName);
        }
    }

    /**
     * Apply description from registry to existing schema if missing.
     */
    private function applyDescriptionIfMissing(string $schemaName): void
    {
        $description = $this->classMapRegistry->getDescription($schemaName);

        if ($description === null) {
            return;
        }

        /** @var array<string, Schema> $schemas */
        $schemas = $this->components->schemas ?? [];

        if (!isset($schemas[$schemaName])) {
            return;
        }

        $schema = $schemas[$schemaName];

        if ($schema->description === null) {
            $schema->description = $description;
        }
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function addResponse(string $name, array $definition): void
    {
        $responses = $this->components->responses ?? [];
        $responses[$name] = new Response($definition);
        $this->components->responses = $responses;
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function addParameter(string $name, array $definition): void
    {
        $parameters = $this->components->parameters ?? [];
        $parameters[$name] = new Parameter($definition);
        $this->components->parameters = $parameters;
    }

    /**
     * Register schemas for dependencies found in schema.
     */
    private function registerDependencies(Schema|Reference $node): void
    {
        if ($node instanceof Reference) {
            $schemaName = $this->parseSchemaName($node->getReference());

            if (!$this->hasSchema($schemaName)) {
                $className = $this->classMapRegistry->get($schemaName);
                if ($className !== null) {
                    $this->ensureSchema($className);
                }
            }

            return;
        }

        foreach ($node->properties ?? [] as $property) {
            $this->registerDependencies($property);
        }

        if ($node->items instanceof Schema || $node->items instanceof Reference) {
            $this->registerDependencies($node->items);
        }

        foreach ($node->allOf ?? [] as $allOfItem) {
            $this->registerDependencies($allOfItem);
        }

        foreach ($node->oneOf ?? [] as $oneOfItem) {
            $this->registerDependencies($oneOfItem);
        }
    }

    private function parseSchemaName(string $ref): string
    {
        return substr($ref, strlen('#/components/schemas/'));
    }

    /**
     * Resolve appropriate strategy (SchemaBuilder) for the given class.
     *
     * @param class-string $className
     */
    private function resolveStrategy(string $className): ?SchemaBuilder
    {
        if (!class_exists($className) && !enum_exists($className)) {
            return null;
        }

        if (enum_exists($className) && is_subclass_of($className, BackedEnum::class)) {
            return $this->enumBuilder;
        }

        if (is_subclass_of($className, JsonResource::class)) {
            return $this->resourceBuilder;
        }

        if (is_subclass_of($className, FormRequest::class)) {
            return $this->requestBuilder;
        }

        return null;
    }

    /**
     * @return array<string, Schema>
     */
    public function filterUsedSchemas(): array
    {
        // Apply descriptions registered after schema creation
        $this->applyAllPendingDescriptions();

        /** @var array<string, Schema> $schemas */
        $schemas = $this->components->schemas ?? [];
        $filtered = [];
        $usedNames = $this->usedSchemas;

        // Mark nested schemas as used recursively
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($schemas as $name => $schema) {
                if (!isset($usedNames[$name])) {
                    continue;
                }

                $refs = $this->extractSchemaRefs($schema);
                foreach ($refs as $refName) {
                    if (isset($schemas[$refName]) && !isset($usedNames[$refName])) {
                        $usedNames[$refName] = true;
                        $changed = true;
                    }
                }
            }
        }

        foreach ($schemas as $name => $schema) {
            if (isset($usedNames[$name])) {
                $filtered[$name] = $schema;
            }
        }

        return $filtered;
    }

    /**
     * @return array<int, string>
     */
    private function extractSchemaRefs(Schema $schema): array
    {
        $refs = [];
        $this->collectRefs($schema, $refs);

        return $refs;
    }

    /**
     * @param array<int, string> $refs
     */
    private function collectRefs(Schema|Reference $node, array &$refs): void
    {
        if ($node instanceof Reference) {
            $ref = $node->getReference();
            if (str_starts_with($ref, '#/components/schemas/')) {
                $refs[] = $this->parseSchemaName($ref);
            }

            return;
        }

        foreach ($node->properties ?? [] as $property) {
            $this->collectRefs($property, $refs);
        }

        if ($node->items instanceof Schema || $node->items instanceof Reference) {
            $this->collectRefs($node->items, $refs);
        }

        foreach ($node->allOf ?? [] as $allOfItem) {
            $this->collectRefs($allOfItem, $refs);
        }

        foreach ($node->oneOf ?? [] as $oneOfItem) {
            $this->collectRefs($oneOfItem, $refs);
        }
    }
}

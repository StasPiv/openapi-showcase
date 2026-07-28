<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\PathItemPipes;

use App\Http\Requests\Contracts\HasValidationRules;
use App\Http\Requests\PaginatedRequest;
use App\Rules\ArrayOf;
use App\Rules\NestedRequest;
use App\Support\Scribe\OpenApi\Builders\RequestSchemaBuilder;
use App\Support\Scribe\OpenApi\Contracts\PathItemPipe;
use App\Support\Scribe\OpenApi\DataTransferObjects\PathItemContext;
use App\Support\Scribe\OpenApi\SchemaService;
use cebe\openapi\spec\Parameter;
use cebe\openapi\spec\Reference;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use ReflectionFunctionAbstract;
use ReflectionNamedType;

/**
 * Replaces inline parameters with $ref references.
 */
readonly class QueryParameterPipe implements PathItemPipe
{
    public function __construct(
        private RequestSchemaBuilder $schemaBuilder,
        private SchemaService $schemaService,
    ) {}

    public function handle(PathItemContext $context, Closure $next): PathItemContext
    {
        if (!empty($context->operation->parameters)) {
            $this->schemaService->ensurePaginationParameters();

            $paginationParams = array_keys($this->schemaBuilder->getRulesFromClass(PaginatedRequest::class));
            $nestedSchemas = $this->getNestedSchemas($context->method);

            // When requestBody exists (typically POST/PUT/PATCH), nested fields belong in body, not query params
            $skipNestedQueryParams = $context->operation->requestBody !== null;

            $processedNestedFields = [];
            $newParameters = [];

            foreach ($context->operation->parameters as $parameter) {
                if ($parameter instanceof Reference) {
                    $newParameters[] = $parameter;

                    continue;
                }

                $paramName = $parameter->name;
                $paramIn = $parameter->in ?? '';

                if ($this->isPaginationParam($paramIn, $paramName, $paginationParams)) {
                    $newParameters[] = new Reference(
                        ['$ref' => '#/components/parameters/' . $paramName],
                        Parameter::class
                    );

                    continue;
                }

                // Skip original parent parameter - it will be replaced when we process expanded nested fields
                // This handles the case when original 'filter' comes BEFORE 'filter.status' in the iteration
                if (isset($nestedSchemas[$paramName])) {
                    continue;
                }

                // Check if this is an expanded nested field (e.g., filter.status from NestedRequest)
                $nestedParent = $this->findNestedParent($paramName, $nestedSchemas);

                if ($nestedParent !== null) {
                    // Skip nested fields entirely when they belong in request body
                    if ($skipNestedQueryParams) {
                        continue;
                    }

                    // For GET requests, replace expanded fields with a single $ref parameter for the parent
                    if (!isset($processedNestedFields[$nestedParent])) {
                        $processedNestedFields[$nestedParent] = true;
                        $schemaData = $nestedSchemas[$nestedParent];

                        if ($this->schemaService->ensureSchema($schemaData['class'])) {
                            $this->schemaService->markSchemaUsed($schemaData['name']);

                            $paramConfig = [
                                'name' => $nestedParent,
                                'in' => 'query',
                                'style' => 'deepObject',
                                'explode' => true,
                                'schema' => new Reference(['$ref' => '#/components/schemas/' . $schemaData['name']]),
                            ];

                            if ($schemaData['required']) {
                                $paramConfig['required'] = true;
                            }

                            $newParameters[] = new Parameter($paramConfig);
                        }
                    }

                    continue;
                }

                $newParameters[] = $parameter;
            }

            $context->operation->parameters = $newParameters;
        }

        return $next($context);
    }

    /**
     * Find if parameter name is an expanded nested field (e.g., filter.status -> filter).
     *
     * @param array<string, array{class: class-string, name: string, required: bool}> $nestedSchemas
     */
    private function findNestedParent(string $paramName, array $nestedSchemas): ?string
    {
        foreach (array_keys($nestedSchemas) as $nestedField) {
            if (str_starts_with($paramName, $nestedField . '.')) {
                return $nestedField;
            }
        }

        return null;
    }

    /**
     * @param array<int, string> $paginationParams
     */
    private function isPaginationParam(string $paramIn, string $paramName, array $paginationParams): bool
    {
        return $paramIn === 'query' && in_array($paramName, $paginationParams, true);
    }

    /**
     * Get nested schemas from FormRequest rules.
     *
     * @return array<string, array{class: class-string, name: string, required: bool}>
     */
    private function getNestedSchemas(ReflectionFunctionAbstract $method): array
    {
        $requestClass = $this->getFormRequestClass($method);

        if ($requestClass === null) {
            return [];
        }

        $request = new $requestClass();
        $rules = $this->getRules($request);
        $result = [];

        foreach ($rules as $field => $fieldRules) {
            $normalizedRules = $this->normalizeRules($fieldRules);
            $isRequired = $this->hasRequiredRule($normalizedRules);

            foreach ($normalizedRules as $rule) {
                if ($rule instanceof NestedRequest) {
                    $class = $rule->getRequestClass();
                    $result[$field] = [
                        'class' => $class,
                        'name' => class_basename($class),
                        'required' => $isRequired,
                    ];

                    break;
                }

                if ($rule instanceof ArrayOf) {
                    $class = $rule->getRequestClass();
                    $result[$field] = [
                        'class' => $class,
                        'name' => class_basename($class),
                        'required' => $isRequired,
                    ];

                    break;
                }
            }
        }

        return $result;
    }

    /**
     * Check if rules contain 'required' rule.
     *
     * @param array<int, mixed> $rules
     */
    private function hasRequiredRule(array $rules): bool
    {
        return in_array('required', $rules, true);
    }

    /**
     * Get FormRequest class from method parameters.
     *
     * @return class-string<FormRequest>|null
     */
    private function getFormRequestClass(ReflectionFunctionAbstract $method): ?string
    {
        foreach ($method->getParameters() as $param) {
            $type = $param->getType();

            if (!$type instanceof ReflectionNamedType) {
                continue;
            }

            if ($type->isBuiltin()) {
                continue;
            }

            $typeName = $type->getName();

            if (is_subclass_of($typeName, FormRequest::class)) {
                return $typeName;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function getRules(FormRequest $request): array
    {
        if ($request instanceof HasValidationRules) {
            return $request->rules();
        }

        return [];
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
}

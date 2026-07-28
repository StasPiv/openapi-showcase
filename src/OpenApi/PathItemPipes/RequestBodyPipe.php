<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\PathItemPipes;

use App\Support\Scribe\OpenApi\Contracts\PathItemPipe;
use App\Support\Scribe\OpenApi\DataTransferObjects\PathItemContext;
use App\Support\Scribe\OpenApi\SchemaService;
use cebe\openapi\spec\Reference;
use cebe\openapi\spec\RequestBody;
use cebe\openapi\spec\Schema;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use ReflectionFunctionAbstract;
use ReflectionNamedType;

/**
 * Replaces inline request body with $ref to schema.
 *
 * Uses ReflectionMethod to detect FormRequest class from controller method parameters,
 * then generates schema lazily via SchemaService::ensureSchema().
 */
readonly class RequestBodyPipe implements PathItemPipe
{
    public function __construct(
        private SchemaService $schemaService,
    ) {}

    public function handle(PathItemContext $context, Closure $next): PathItemContext
    {
        if (in_array('GET', $context->endpoint->httpMethods, true)) {
            unset($context->operation->requestBody);

            return $next($context);
        }

        $requestBody = $context->operation->requestBody;

        if ($requestBody instanceof RequestBody) {
            $mediaType = $requestBody->content['application/json'] ?? null;

            if ($mediaType !== null) {
                $schema = $mediaType->schema;

                if ($schema instanceof Schema && !empty($schema->properties)) {
                    $requestClass = $this->getFormRequestClass($context->method);

                    if ($requestClass !== null && $this->schemaService->ensureSchema($requestClass)) {
                        $schemaName = class_basename($requestClass);
                        $this->schemaService->markSchemaUsed($schemaName);
                        $mediaType->schema = new Reference(['$ref' => '#/components/schemas/' . $schemaName]);
                    }
                }
            }
        }

        return $next($context);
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
}

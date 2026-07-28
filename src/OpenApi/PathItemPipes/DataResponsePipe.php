<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\PathItemPipes;

use App\Http\Resources\PaginationMeta;
use App\Support\Scribe\OpenApi\Contracts\PathItemPipe;
use App\Support\Scribe\OpenApi\DataTransferObjects\PathItemContext;
use App\Support\Scribe\OpenApi\DataTransferObjects\ResourceInfo;
use App\Support\Scribe\OpenApi\SchemaService;
use cebe\openapi\spec\Reference;
use cebe\openapi\spec\Response;
use cebe\openapi\spec\Schema;
use Closure;
use Knuckles\Scribe\Attributes\ResponseFromApiResource;
use ReflectionAttribute;
use ReflectionFunctionAbstract;

/**
 * Replaces inline data responses with $ref references.
 *
 * Uses ReflectionMethod to get resource info from controller attributes,
 * then generates schemas lazily via SchemaService::ensureSchema().
 */
readonly class DataResponsePipe implements PathItemPipe
{
    public function __construct(
        private SchemaService $schemaService,
    ) {}

    public function handle(PathItemContext $context, Closure $next): PathItemContext
    {
        if ($context->operation->responses !== null) {
            $resourceInfo = $this->getResourceInfo($context->method);

            if ($resourceInfo instanceof ResourceInfo) {
                foreach ($context->operation->responses as $response) {
                    if ($response instanceof Reference) {
                        continue;
                    }

                    $this->processResponse($response, $resourceInfo);
                }
            }
        }

        return $next($context);
    }

    private function getResourceInfo(ReflectionFunctionAbstract $method): ?ResourceInfo
    {
        $attributes = $method->getAttributes(ResponseFromApiResource::class, ReflectionAttribute::IS_INSTANCEOF);

        if ($attributes === []) {
            return null;
        }

        /** @var ResponseFromApiResource $instance */
        $instance = $attributes[0]->newInstance();

        /** @var class-string $class */
        $class = $instance->name;

        return new ResourceInfo(
            class: $class,
            isCollection: $instance->isCollection(),
        );
    }

    private function processResponse(Response $response, ResourceInfo $resourceInfo): void
    {
        $mediaType = $response->content['application/json'] ?? null;

        if ($mediaType === null) {
            return;
        }

        $schema = $mediaType->schema;

        if (!$schema instanceof Schema) {
            return;
        }

        if (!isset($schema->properties['data'])) {
            return;
        }

        if (!$this->schemaService->ensureSchema($resourceInfo->class)) {
            return;
        }

        $schemaName = class_basename($resourceInfo->class);
        $this->schemaService->markSchemaUsed($schemaName);

        $dataRef = new Reference(['$ref' => '#/components/schemas/' . $schemaName]);

        if ($resourceInfo->isCollection) {
            $dataSchema = new Schema([]);
            $dataSchema->type = 'array';
            $dataSchema->items = $dataRef;

            $schema->properties = [...$schema->properties, 'data' => $dataSchema];

            if (isset($schema->properties['meta'])) {
                $schema->properties = [...$schema->properties, 'meta' => $this->buildMetaSchema($resourceInfo->extraMetaClass)];
            }
        } else {
            $schema->properties = [...$schema->properties, 'data' => $dataRef];
        }
    }

    /**
     * @param class-string|null $extraMetaClass
     */
    private function buildMetaSchema(?string $extraMetaClass): Schema|Reference
    {
        $this->schemaService->ensureSchema(PaginationMeta::class);
        $this->schemaService->markSchemaUsed('PaginationMeta');

        $paginationRef = new Reference(['$ref' => '#/components/schemas/PaginationMeta']);

        if ($extraMetaClass !== null) {
            $this->schemaService->ensureSchema($extraMetaClass);
            $extraMetaSchemaName = class_basename($extraMetaClass);

            if ($this->schemaService->hasSchema($extraMetaSchemaName)) {
                $this->schemaService->markSchemaUsed($extraMetaSchemaName);

                $extraSchema = new Schema([]);
                $extraSchema->type = 'object';
                $extraSchema->properties = [
                    'extra' => new Reference(['$ref' => '#/components/schemas/' . $extraMetaSchemaName]),
                ];

                $allOfSchema = new Schema([]);
                $allOfSchema->allOf = [$paginationRef, $extraSchema];

                return $allOfSchema;
            }
        }

        return $paginationRef;
    }
}

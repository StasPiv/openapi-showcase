<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\PathItemPipes;

use App\Support\Scribe\OpenApi\Contracts\PathItemPipe;
use App\Support\Scribe\OpenApi\DataTransferObjects\PathItemContext;
use App\Support\Scribe\OpenApi\SchemaService;
use cebe\openapi\spec\MediaType;
use cebe\openapi\spec\Reference;
use cebe\openapi\spec\Response;
use cebe\openapi\spec\Schema;
use Closure;
use Knuckles\Scribe\Attributes\Response as ResponseAttribute;
use ReflectionFunctionAbstract;

/**
 * Replaces inline error responses with $ref references to components/responses.
 *
 * Uses ReflectionMethod to find Response attributes on controller methods,
 * then generates response components lazily via SchemaService::ensureErrorResponse().
 */
readonly class ErrorResponsePipe implements PathItemPipe
{
    public function __construct(
        private SchemaService $schemaService,
    ) {}

    public function handle(PathItemContext $context, Closure $next): PathItemContext
    {
        if ($context->operation->responses !== null) {
            $attributesByStatus = $this->getErrorResponsesByStatus($context->method);
            $responses = $context->operation->responses;

            foreach ($attributesByStatus as $status => $attributeClasses) {
                $statusKey = (string) $status;

                if (!isset($responses[$statusKey])) {
                    continue;
                }

                // Ensure all response components exist
                $validClasses = [];
                foreach ($attributeClasses as $responseClass) {
                    if ($this->schemaService->ensureErrorResponse($responseClass)) {
                        $validClasses[] = $responseClass;
                    }
                }

                if ($validClasses === []) {
                    continue;
                }

                if (count($validClasses) === 1) {
                    $shortName = class_basename($validClasses[0]);
                    $responses[$statusKey] = new Reference(
                        ['$ref' => '#/components/responses/' . $shortName],
                        Response::class
                    );
                } else {
                    $responses[$statusKey] = $this->createOneOfResponse($validClasses);
                }
            }

            $context->operation->responses = $responses;
        }

        return $next($context);
    }

    /**
     * @param list<class-string<ResponseAttribute>> $responseClasses
     */
    private function createOneOfResponse(array $responseClasses): Response
    {
        $refs = [];
        $names = [];

        foreach ($responseClasses as $responseClass) {
            $shortName = class_basename($responseClass);
            $names[] = $shortName;
            $refs[] = new Reference(['$ref' => '#/components/schemas/' . $shortName]);
        }

        $schema = new Schema([]);
        $schema->oneOf = $refs;

        $mediaType = new MediaType([]);
        $mediaType->schema = $schema;

        $response = new Response([]);
        $response->description = implode(' | ', $names);
        $response->content = ['application/json' => $mediaType];

        return $response;
    }

    /**
     * Get error Response attributes grouped by status code.
     *
     * @return array<int, list<class-string<ResponseAttribute>>>
     */
    private function getErrorResponsesByStatus(ReflectionFunctionAbstract $method): array
    {
        $byStatus = [];

        foreach ($method->getAttributes() as $attr) {
            $className = $attr->getName();

            if (!is_subclass_of($className, ResponseAttribute::class)) {
                continue;
            }

            /** @var ResponseAttribute $instance */
            $instance = $attr->newInstance();
            $byStatus[$instance->status][] = $className;
        }

        return $byStatus;
    }
}

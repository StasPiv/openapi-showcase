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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Generates 404 responses and URL parameters from route model binding.
 */
readonly class RouteModelBindingPipe implements PathItemPipe
{
    public function __construct(
        private SchemaService $schemaService,
        private Router $router,
    ) {}

    public function handle(PathItemContext $context, Closure $next): PathItemContext
    {
        $route = $this->findRoute($context);

        if (!$route instanceof Route) {
            return $next($context);
        }

        $bindings = $this->getModelBindings($route);

        if ($bindings === []) {
            return $next($context);
        }

        $this->registerUrlParameters($context, $bindings);
        $this->addNotFoundResponses($context, $bindings);

        return $next($context);
    }

    /**
     * @param array<string, string> $bindings paramName => modelName
     */
    private function registerUrlParameters(PathItemContext $context, array $bindings): void
    {
        foreach ($bindings as $paramName => $modelName) {
            $this->schemaService->ensureModelUrlParameter($paramName, $modelName);
        }

        // Remove path parameters from operation level — they are added at path level by pathParameters()
        $existingParameters = $context->operation->parameters ?? [];
        $filtered = [];

        foreach ($existingParameters as $parameter) {
            if ($parameter instanceof Reference) {
                $filtered[] = $parameter;

                continue;
            }

            $paramIn = $parameter->in ?? '';

            if ($paramIn === 'path' && isset($bindings[$parameter->name])) {
                continue;
            }

            $filtered[] = $parameter;
        }

        $context->operation->parameters = $filtered;
    }

    /**
     * @param array<string, string> $bindings paramName => modelName
     */
    private function addNotFoundResponses(PathItemContext $context, array $bindings): void
    {
        if (isset($context->operation->responses['404'])) {
            return;
        }

        $modelNames = array_values($bindings);

        if (count($modelNames) === 1) {
            $this->addSingleNotFoundResponse($context, $modelNames[0]);
        } else {
            $this->addOneOfNotFoundResponse($context, $modelNames);
        }
    }

    private function findRoute(PathItemContext $context): ?Route
    {
        $uri = $context->endpoint->uri;
        $methods = $context->endpoint->httpMethods;

        return collect($this->router->getRoutes())->first(function (Route $route) use ($uri, $methods): bool {
            if ($route->uri() !== $uri) {
                return false;
            }

            $routeMethods = array_diff($route->methods(), ['HEAD']);

            return array_intersect($methods, $routeMethods) !== [];
        });
    }

    /**
     * Get model bindings as paramName => modelName mapping.
     *
     * @return array<string, string>
     */
    private function getModelBindings(Route $route): array
    {
        $bindings = [];

        /** @var array<int, string> $urlParamNames */
        $urlParamNames = $route->parameterNames();

        foreach ($urlParamNames as $paramName) {
            $modelName = $this->getModelNameFromExplicitBinding($paramName);

            if ($modelName !== null) {
                $bindings[$paramName] = $modelName;

                continue;
            }

            $modelName = $this->getModelNameFromImplicitBinding($route, $paramName);

            if ($modelName !== null) {
                $bindings[$paramName] = $modelName;
            }
        }

        return $bindings;
    }

    private function getModelNameFromExplicitBinding(string $paramName): ?string
    {
        $binder = $this->router->getBindingCallback($paramName);

        if (!$binder instanceof Closure) {
            return null;
        }

        try {
            $reflection = new ReflectionFunction($binder);
            $staticVars = $reflection->getStaticVariables();

            // Route::model() stores class directly
            if (isset($staticVars['class']) && is_string($staticVars['class'])) {
                $className = $staticVars['class'];

                if (is_subclass_of($className, Model::class)) {
                    return class_basename($className);
                }
            }

            // Route::bind() with class stores binding class name
            if (isset($staticVars['binding']) && is_string($staticVars['binding'])) {
                return $this->getModelNameFromBindingClass($staticVars['binding']);
            }
        } catch (ReflectionException) {
            return null;
        }

        return null;
    }

    private function getModelNameFromBindingClass(string $bindingClass): ?string
    {
        if (!class_exists($bindingClass)) {
            return null;
        }

        try {
            $reflection = new ReflectionClass($bindingClass);
            $method = $reflection->getMethod('bind');
            $returnType = $method->getReturnType();

            if (!$returnType instanceof ReflectionNamedType) {
                return null;
            }

            $typeName = $returnType->getName();

            if (!is_subclass_of($typeName, Model::class)) {
                return null;
            }

            return class_basename($typeName);
        } catch (ReflectionException) {
            return null;
        }
    }

    private function getModelNameFromImplicitBinding(Route $route, string $paramName): ?string
    {
        /** @var ReflectionParameter $parameter */
        foreach ($route->signatureParameters() as $parameter) {
            $modelName = $this->getModelNameFromParameter($parameter);

            if ($modelName === null) {
                continue;
            }

            $expectedParamName = lcfirst($modelName) . 'Id';

            if ($expectedParamName === $paramName) {
                return $modelName;
            }
        }

        return null;
    }

    private function getModelNameFromParameter(ReflectionParameter $parameter): ?string
    {
        $type = $parameter->getType();

        if (!$type instanceof ReflectionNamedType) {
            return null;
        }

        if ($type->isBuiltin()) {
            return null;
        }

        $className = $type->getName();

        if (!is_subclass_of($className, Model::class)) {
            return null;
        }

        return class_basename($className);
    }

    private function addSingleNotFoundResponse(PathItemContext $context, string $modelName): void
    {
        $schemaName = $this->schemaService->ensureNotFoundResponse($modelName);

        $context->operation->responses->addResponse('404', new Reference(['$ref' => '#/components/responses/' . $schemaName]));
    }

    /**
     * @param array<string> $modelNames
     */
    private function addOneOfNotFoundResponse(PathItemContext $context, array $modelNames): void
    {
        $schemaRefs = [];
        $descriptions = [];

        foreach ($modelNames as $modelName) {
            $schemaName = $this->schemaService->ensureNotFoundResponse($modelName);
            $schemaRefs[] = new Reference(['$ref' => '#/components/schemas/' . $schemaName]);
            $descriptions[] = $modelName . ' not found';
        }

        $oneOfSchema = new Schema([]);
        $oneOfSchema->oneOf = $schemaRefs;

        $mediaType = new MediaType([]);
        $mediaType->schema = $oneOfSchema;

        $response = new Response([]);
        $response->description = implode(' | ', $descriptions);
        $response->content = ['application/json' => $mediaType];

        $context->operation->responses->addResponse('404', $response);
    }
}

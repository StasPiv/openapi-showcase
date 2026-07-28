<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi;

use App\Support\Scribe\OpenApi\DataTransferObjects\PathItemContext;
use App\Support\Scribe\OpenApi\PathItemPipes\PathItemPipeline;
use cebe\openapi\spec\Operation;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Knuckles\Camel\Output\OutputEndpointData;
use Knuckles\Scribe\Tools\DocumentationConfig;
use Knuckles\Scribe\Writing\OpenApiSpecGenerators\OpenApiGenerator;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use RuntimeException;
use stdClass;

/**
 * OpenAPI Generator that adds $ref references to components/schemas and components/responses.
 *
 * This generator uses lazy schema generation - schemas are created on-demand
 * when replacers encounter endpoints that need them.
 */
class SchemaRefGenerator extends OpenApiGenerator
{
    public function __construct(
        DocumentationConfig $config,
        private readonly PathItemPipeline $pathItemPipeline,
        private readonly SchemaService $schemaService,
        private readonly Router $router,
    ) {
        parent::__construct($config);
    }

    /**
     * @param array<string, mixed> $root
     * @param array<int, array{description: string, name: string, endpoints: OutputEndpointData[]}> $groupedEndpoints
     * @return array<string, mixed>
     */
    public function root(array $root, array $groupedEndpoints): array
    {
        $components = $this->schemaService->getComponents();
        $components->schemas = $this->schemaService->filterUsedSchemas();

        /** @var array<string, mixed> $existingComponents */
        $existingComponents = $root['components'] ?? [];
        $root['components'] = array_merge($existingComponents, (array) $components->getSerializableData());

        return $root;
    }

    /**
     * @param array<string, mixed> $pathItem
     * @param array<int, array{description: string, name: string, endpoints: mixed[]}> $groupedEndpoints
     * @return array<string, mixed>
     */
    public function pathItem(array $pathItem, array $groupedEndpoints, OutputEndpointData $endpoint): array
    {
        // Scribe may pass empty stdClass instead of array for endpoints without responses
        if (isset($pathItem['responses']) && $pathItem['responses'] instanceof stdClass) {
            $pathItem['responses'] = (array) $pathItem['responses'];
        }

        $method = $this->getEndpointMethod($endpoint);

        $context = new PathItemContext(
            operation: new Operation($pathItem),
            method: $method,
            groupedEndpoints: $groupedEndpoints,
            endpoint: $endpoint,
        );

        $context = $this->pathItemPipeline->process($context);

        return (array) $context->operation->getSerializableData();
    }

    private function getEndpointMethod(OutputEndpointData $endpoint): ReflectionFunctionAbstract
    {
        $route = $this->findRoute($endpoint);

        if (!$route instanceof Route) {
            throw new RuntimeException("Route not found for endpoint: {$endpoint->uri}");
        }

        $action = $route->getAction();

        if (!is_array($action) || !isset($action['controller'])) {
            throw new RuntimeException("Controller not found for route: {$endpoint->uri}");
        }

        // Controller action format: "App\Http\Controllers\SomeController@method" or "App\Http\Controllers\SomeController"
        $controllerAction = $action['controller'];

        if (!is_string($controllerAction)) {
            throw new RuntimeException("Invalid controller action for route: {$endpoint->uri}");
        }

        $parts = explode('@', $controllerAction);
        $controllerClass = $parts[0];
        $methodName = $parts[1] ?? '__invoke';

        if (!class_exists($controllerClass)) {
            throw new RuntimeException("Controller class not found: {$controllerClass}");
        }

        return new ReflectionMethod($controllerClass, $methodName);
    }

    private function findRoute(OutputEndpointData $endpoint): ?Route
    {
        $uri = $endpoint->uri;
        $methods = $endpoint->httpMethods;

        return collect($this->router->getRoutes())->first(function (Route $route) use ($uri, $methods): bool {
            if ($route->uri() !== $uri) {
                return false;
            }

            $routeMethods = array_diff($route->methods(), ['HEAD']);

            return array_intersect($methods, $routeMethods) !== [];
        });
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $endpoints
     * @param array<string, mixed> $urlParameters
     * @return array<string, mixed>
     */
    public function pathParameters(array $parameters, array $endpoints, array $urlParameters): array
    {
        $result = [];

        foreach ($parameters as $name => $paramData) {
            $result[$name] = $this->schemaService->hasParameter($name) ? ['$ref' => '#/components/parameters/' . $name] : $paramData;
        }

        return $result;
    }
}

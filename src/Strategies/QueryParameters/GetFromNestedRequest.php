<?php

declare(strict_types=1);

namespace App\Support\Scribe\Strategies\QueryParameters;

use App\Http\Requests\Contracts\HasValidationRules;
use App\Rules\NestedRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;
use Knuckles\Camel\Extraction\ExtractedEndpointData;
use Knuckles\Scribe\Extracting\FindsFormRequestForMethod;
use Knuckles\Scribe\Extracting\ParsesValidationRules;
use Knuckles\Scribe\Extracting\Strategies\Strategy;
use ReflectionClass;
use ReflectionFunctionAbstract;

/**
 * Expands NestedRequest rules into dot-notation parameters for HTML documentation.
 *
 * This strategy finds query parameters that use NestedRequest validation rule
 * and expands them into individual fields with dot-notation (e.g., filter.status, filter.from).
 *
 * The OpenAPI generator will later collapse these back into a single $ref parameter.
 */
class GetFromNestedRequest extends Strategy
{
    use ParsesValidationRules;
    use FindsFormRequestForMethod;

    /**
     * @param array<string, mixed> $routeRules
     * @return array<string, mixed>|null
     */
    public function __invoke(ExtractedEndpointData $endpointData, array $routeRules = []): ?array
    {
        if (!$endpointData->method instanceof ReflectionFunctionAbstract || !$endpointData->route instanceof Route) {
            return [];
        }

        return $this->getExpandedParameters($endpointData->method, $endpointData->route);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getExpandedParameters(ReflectionFunctionAbstract $method, Route $route): array
    {
        $formRequestClass = $this->getFormRequestReflectionClass($method);

        if (!$formRequestClass instanceof ReflectionClass) {
            return [];
        }

        /** @var FormRequest $formRequest */
        $formRequest = new ($formRequestClass->getName());
        $formRequest->setRouteResolver(fn() => $route->bind($formRequest));
        $formRequest->server->set('REQUEST_METHOD', $route->methods()[0]);

        if (!$formRequest instanceof HasValidationRules) {
            return [];
        }

        $rules = $formRequest->rules();
        $expandedParams = [];

        foreach ($rules as $field => $fieldRules) {
            $nestedClass = $this->findNestedRequestClass($fieldRules);

            if ($nestedClass === null) {
                continue;
            }

            $nestedParams = $this->expandNestedRequest($field, $nestedClass);
            $expandedParams = array_merge($expandedParams, $nestedParams);
        }

        return $expandedParams;
    }

    /**
     * @return class-string<HasValidationRules>|null
     */
    private function findNestedRequestClass(mixed $rules): ?string
    {
        $normalizedRules = is_array($rules) ? $rules : (is_string($rules) ? explode('|', $rules) : [$rules]);

        foreach ($normalizedRules as $rule) {
            if ($rule instanceof NestedRequest) {
                return $rule->getRequestClass();
            }
        }

        return null;
    }

    /**
     * Expand nested request rules into dot-notation parameters.
     *
     * @param class-string<HasValidationRules> $nestedClass
     * @return array<string, array<string, mixed>>
     */
    private function expandNestedRequest(string $parentField, string $nestedClass): array
    {
        $nestedRequest = new $nestedClass();
        $rules = $nestedRequest->rules();
        $customData = $this->getCustomParameterData($nestedRequest);

        $parsedParams = $this->getParametersFromValidationRules($rules, $customData);
        /** @var array<array<string, mixed>> $parsedParams */
        $normalizedParams = $this->normaliseArrayAndObjectParameters($parsedParams);

        $result = [];

        foreach ($normalizedParams as $name => $details) {
            if (!is_array($details)) {
                continue;
            }
            /** @var array<string, mixed> $details */
            $prefixedName = $parentField . '.' . $name;
            $details['name'] = $prefixedName;
            $result[$prefixedName] = $details;
        }

        return $result;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getCustomParameterData(HasValidationRules $request): array
    {
        if (method_exists($request, 'queryParameters')) {
            /** @var array<string, array<string, mixed>> */
            return $request->queryParameters();
        }

        return [];
    }
}

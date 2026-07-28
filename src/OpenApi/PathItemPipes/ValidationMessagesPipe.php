<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\PathItemPipes;

use App\Rules\Contracts\DocumentableRule;
use App\Rules\NestedRequest;
use App\Support\Scribe\OpenApi\Contracts\PathItemPipe;
use App\Support\Scribe\OpenApi\DataTransferObjects\PathItemContext;
use cebe\openapi\spec\MediaType;
use cebe\openapi\spec\Reference;
use cebe\openapi\spec\Response;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use ReflectionFunctionAbstract;
use ReflectionNamedType;
use Throwable;

/**
 * Enhances 422 validation error response with specific messages from FormRequest::messages().
 *
 * If the controller method has a FormRequest parameter with custom messages(),
 * those messages are used to generate a more specific example for the 422 response.
 */
readonly class ValidationMessagesPipe implements PathItemPipe
{
    public function handle(PathItemContext $context, Closure $next): PathItemContext
    {
        if ($context->operation->responses === null) {
            return $next($context);
        }

        $requestClass = $this->getFormRequestClass($context->method);

        if ($requestClass === null) {
            return $next($context);
        }

        $messages = $this->getValidationMessages($requestClass);

        if ($messages === []) {
            return $next($context);
        }

        if (isset($context->operation->responses['422'])) {
            $this->updateValidationExample($context, $messages);
        } else {
            $responses = $context->operation->responses;
            $responses['422'] = $this->createInlineValidationResponse($messages);
            $context->operation->responses = $responses;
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

    /**
     * Get validation messages from FormRequest.
     *
     * Combines messages from (in increasing order of priority):
     * 1. DocumentableRule implementations in FormRequest::rules()
     * 2. FormRequest::messages() method (overrides rule messages)
     *
     * @param class-string<FormRequest> $requestClass
     * @return array<string, string>
     */
    private function getValidationMessages(string $requestClass): array
    {
        try {
            $request = new $requestClass();
            $messages = [];

            // Get messages from messages() method
            if (method_exists($request, 'messages')) {
                /** @var array<string, string> $customMessages */
                $customMessages = $request->messages();
                $messages = $customMessages;
            }

            // Get messages from DocumentableRule implementations in rules()
            if (method_exists($request, 'rules')) {
                /** @var array<string, array<int, mixed>> $rules */
                $rules = $request->rules();
                $documentableMessages = $this->extractDocumentableMessages($rules);
                $messages = array_merge($documentableMessages, $messages);
            }

            return $messages;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Extract messages from DocumentableRule implementations.
     *
     * @param array<string, array<int, mixed>> $rules
     * @return array<string, string>
     */
    private function extractDocumentableMessages(array $rules, string $prefix = ''): array
    {
        $messages = [];

        foreach ($rules as $field => $fieldRules) {
            if (!is_array($fieldRules)) {
                continue;
            }

            $fullField = $prefix !== '' ? $prefix . '.' . $field : $field;

            foreach ($fieldRules as $rule) {
                if ($rule instanceof DocumentableRule) {
                    $messages[$fullField . '.' . class_basename($rule::class)] = $rule->getDocumentationMessage();
                }

                if ($rule instanceof NestedRequest) {
                    $nestedRequest = new ($rule->getRequestClass())();
                    if (method_exists($nestedRequest, 'rules')) {
                        /** @var array<string, array<int, mixed>> $nestedRules */
                        $nestedRules = $nestedRequest->rules();
                        $nestedMessages = $this->extractDocumentableMessages($nestedRules, $fullField);
                        $messages = array_merge($messages, $nestedMessages);
                    }
                }
            }
        }

        return $messages;
    }

    /**
     * Update 422 response example with specific validation messages.
     *
     * @param array<string, string> $messages
     */
    private function updateValidationExample(PathItemContext $context, array $messages): void
    {
        $responses = $context->operation->responses;
        $response = $responses['422'];

        // Handle Reference - need to create inline response instead
        if ($response instanceof Reference || !$response instanceof Response) {
            $responses['422'] = $this->createInlineValidationResponse($messages);
            $context->operation->responses = $responses;

            return;
        }

        $mediaType = $response->content['application/json'] ?? null;

        if (!$mediaType instanceof MediaType) {
            return;
        }

        $mediaType->example = $this->buildExample($messages);
    }

    /**
     * Create inline 422 response with specific messages.
     *
     * @param array<string, string> $messages
     */
    private function createInlineValidationResponse(array $messages): Response
    {
        $response = new Response([]);
        $response->description = 'Validation failed';

        $mediaType = new MediaType([]);
        $mediaType->example = $this->buildExample($messages);

        $response->content = ['application/json' => $mediaType];

        return $response;
    }

    /**
     * Build example from validation messages.
     *
     * Transforms ['field.rule' => 'Message'] to ['field' => ['Message']].
     *
     * @param array<string, string> $messages
     * @return array{message: string, errors: array<string, list<string>>}
     */
    private function buildExample(array $messages): array
    {
        $errors = [];

        foreach ($messages as $key => $message) {
            // Extract field name: 'basket.totalPriceGross.MoneyFormat' → 'basket.totalPriceGross'
            $parts = explode('.', $key);

            if (count($parts) > 1) {
                array_pop($parts);
            }

            $field = implode('.', $parts);

            if (!isset($errors[$field])) {
                $errors[$field] = [];
            }

            $errors[$field][] = $message;
        }

        return [
            'message' => 'The given data was invalid.',
            'errors' => $errors,
        ];
    }
}

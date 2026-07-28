<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\PathItemPipes;

use App\Http\Resources\PaginationMeta;
use App\Support\Scribe\OpenApi\Contracts\PathItemPipe;
use App\Support\Scribe\OpenApi\DataTransferObjects\PathItemContext;
use App\Support\Scribe\OpenApi\SchemaService;
use cebe\openapi\spec\MediaType;
use cebe\openapi\spec\Reference;
use cebe\openapi\spec\Response;
use cebe\openapi\spec\Responses;
use cebe\openapi\spec\Schema;

use function class_basename;

use Closure;
use Illuminate\Http\Resources\Json\JsonResource;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use ReflectionMethod;
use Throwable;

/**
 * Finds Resource::make/collection/paginated() calls in controller and generates 200 response.
 *
 * Supports:
 * - Resource::make($data)
 * - Resource::collection($data)
 * - Resource::paginated($paginator)
 * - Resource::paginated($paginator)->withExtraMeta(new ExtraMetaClass(...))
 */
readonly class ToArrayResponsePipe implements PathItemPipe
{
    public function __construct(
        private SchemaService $schemaService,
    ) {}

    public function handle(PathItemContext $context, Closure $next): PathItemContext
    {
        if (!$context->method instanceof ReflectionMethod) {
            return $next($context);
        }

        // Skip if 200 response already has proper schema with $ref
        if ($this->hasRefResponse($context)) {
            return $next($context);
        }

        $resourceInfo = $this->findResourceFromController($context->method);

        if ($resourceInfo === null) {
            return $next($context);
        }

        $this->addResourceResponse(
            $context,
            $resourceInfo['class'],
            $resourceInfo['callType'],
            $resourceInfo['extraMetaClass'],
        );

        return $next($context);
    }

    private function hasRefResponse(PathItemContext $context): bool
    {
        $responses = $context->operation->responses ?? [];

        if (!isset($responses['200'])) {
            return false;
        }

        $response = $responses['200'];

        if ($response instanceof Reference) {
            return true;
        }

        if (!$response instanceof Response) {
            return false;
        }

        $content = $response->content;

        if (!is_array($content) || !isset($content['application/json'])) {
            return false;
        }

        $mediaType = $content['application/json'];

        if (!$mediaType instanceof MediaType) {
            return false;
        }

        $schema = $mediaType->schema;

        if (!$schema instanceof Schema) {
            return false;
        }

        $dataSchema = $schema->properties['data'] ?? null;

        return $dataSchema instanceof Reference;
    }

    /**
     * @return array{class: class-string<JsonResource>, callType: 'make'|'collection'|'paginated', extraMetaClass: class-string<JsonResource>|null}|null
     */
    private function findResourceFromController(ReflectionMethod $method): ?array
    {
        try {
            $fileName = $method->getFileName();

            if ($fileName === false || !file_exists($fileName)) {
                return null;
            }

            $code = file_get_contents($fileName);

            if ($code === false) {
                return null;
            }

            $parser = (new ParserFactory())->createForHostVersion();
            $ast = $parser->parse($code);

            if ($ast === null) {
                return null;
            }

            $nodeFinder = new NodeFinder();
            $uses = $this->extractUseStatements($code);
            $namespace = $this->extractNamespace($code);

            // Find the specific method in AST
            $methodNode = $this->findMethodNode($ast, $method->getName(), $nodeFinder);

            if (!$methodNode instanceof ClassMethod) {
                return null;
            }

            // Find return statements only within this method
            /** @var Return_[] $returns */
            $returns = $nodeFinder->findInstanceOf($methodNode->stmts ?? [], Return_::class);

            foreach ($returns as $return) {
                $result = $this->extractResourceFromReturn($return, $namespace, $uses);

                if ($result !== null) {
                    return $result;
                }
            }

            return null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<Node> $ast
     */
    private function findMethodNode(array $ast, string $methodName, NodeFinder $nodeFinder): ?ClassMethod
    {
        /** @var ClassMethod[] $methods */
        $methods = $nodeFinder->findInstanceOf($ast, ClassMethod::class);

        foreach ($methods as $method) {
            if ($method->name->toString() === $methodName) {
                return $method;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $uses
     * @return array{class: class-string<JsonResource>, callType: 'make'|'collection'|'paginated', extraMetaClass: class-string<JsonResource>|null}|null
     */
    private function extractResourceFromReturn(Return_ $return, string $namespace, array $uses): ?array
    {
        $expr = $return->expr;

        // Handle chained call: Resource::paginated()->withExtraMeta(new ExtraMetaClass(...))
        $extraMetaClass = null;
        if ($expr instanceof MethodCall && $expr->name instanceof Identifier && $expr->name->toString() === 'withExtraMeta') {
            $extraMetaClass = $this->extractExtraMetaClass($expr, $namespace, $uses);
            $expr = $expr->var;
        }

        if (!$expr instanceof StaticCall) {
            return null;
        }

        if (!$expr->class instanceof Name) {
            return null;
        }

        if (!$expr->name instanceof Identifier) {
            return null;
        }

        $methodName = $expr->name->toString();

        if (!in_array($methodName, ['make', 'collection', 'paginated'], true)) {
            return null;
        }

        $className = $expr->class->toString();
        $resolvedClass = $this->resolveClassName($className, $namespace, $uses);

        if ($resolvedClass === null) {
            return null;
        }

        if (!is_subclass_of($resolvedClass, JsonResource::class)) {
            return null;
        }

        /** @var 'make'|'collection'|'paginated' $methodName */
        return [
            'class' => $resolvedClass,
            'callType' => $methodName,
            'extraMetaClass' => $extraMetaClass,
        ];
    }

    /**
     * Extract ExtraMeta class from withExtraMeta(new ExtraMetaClass(...)) call.
     *
     * @param array<string, string> $uses
     * @return class-string<JsonResource>|null
     */
    private function extractExtraMetaClass(MethodCall $methodCall, string $namespace, array $uses): ?string
    {
        $args = $methodCall->getArgs();

        if ($args === [] || !$args[0]->value instanceof New_) {
            return null;
        }

        $newExpr = $args[0]->value;

        if (!$newExpr->class instanceof Name) {
            return null;
        }

        $className = $newExpr->class->toString();
        $resolvedClass = $this->resolveClassName($className, $namespace, $uses);

        if ($resolvedClass === null || !is_subclass_of($resolvedClass, JsonResource::class)) {
            return null;
        }

        /** @var class-string<JsonResource> $resolvedClass */
        return $resolvedClass;
    }

    /**
     * @param class-string<JsonResource> $resourceClass
     * @param 'make'|'collection'|'paginated' $callType
     * @param class-string<JsonResource>|null $extraMetaClass
     */
    private function addResourceResponse(
        PathItemContext $context,
        string $resourceClass,
        string $callType,
        ?string $extraMetaClass,
    ): void {
        if ($context->operation->responses === null) {
            $context->operation->responses = new Responses([]);
        }

        $schemaName = class_basename($resourceClass);
        $this->schemaService->ensureSchema($resourceClass);
        $this->schemaService->markSchemaUsed($schemaName);

        $dataRef = new Reference(['$ref' => '#/components/schemas/' . $schemaName]);

        if ($callType === 'make') {
            $dataSchema = $dataRef;
        } else {
            $dataSchema = new Schema([]);
            $dataSchema->type = 'array';
            $dataSchema->items = $dataRef;
        }

        $wrapperSchema = new Schema([]);
        $wrapperSchema->type = 'object';
        $wrapperSchema->properties = ['data' => $dataSchema];

        if ($callType === 'paginated') {
            $wrapperSchema->properties = [
                ...$wrapperSchema->properties,
                'meta' => $this->buildPaginationMetaSchema($extraMetaClass),
            ];
        }

        $mediaType = new MediaType([]);
        $mediaType->schema = $wrapperSchema;

        $response = new Response([]);
        $response->description = 'Successful response';
        $response->content = ['application/json' => $mediaType];

        $context->operation->responses->addResponse('200', $response);
    }

    /**
     * @param class-string<JsonResource>|null $extraMetaClass
     */
    private function buildPaginationMetaSchema(?string $extraMetaClass): Schema
    {
        $this->schemaService->ensureSchema(PaginationMeta::class);
        $this->schemaService->markSchemaUsed('PaginationMeta');

        $paginationMetaRef = new Reference(['$ref' => '#/components/schemas/PaginationMeta']);

        if ($extraMetaClass === null) {
            // No extra meta - return PaginationMeta directly
            return $this->dereferenceToInlineSchema($paginationMetaRef);
        }

        // With extra meta - extend PaginationMeta with 'extra' property
        $extraMetaSchemaName = class_basename($extraMetaClass);
        $this->schemaService->ensureSchema($extraMetaClass);
        $this->schemaService->markSchemaUsed($extraMetaSchemaName);

        $schema = $this->dereferenceToInlineSchema($paginationMetaRef);
        $schema->properties = [
            ...$schema->properties ?? [],
            'extra' => new Reference(['$ref' => '#/components/schemas/' . $extraMetaSchemaName]),
        ];

        return $schema;
    }

    /**
     * Create inline schema that includes PaginationMeta properties.
     */
    private function dereferenceToInlineSchema(Reference $ref): Schema
    {
        // We can't dereference at build time, so use allOf
        $schema = new Schema([]);
        $schema->allOf = [$ref];

        return $schema;
    }

    /**
     * @param array<string, string> $uses
     * @return class-string|null
     */
    private function resolveClassName(string $className, string $namespace, array $uses): ?string
    {
        if (isset($uses[$className])) {
            $fullClass = $uses[$className];

            if (class_exists($fullClass)) {
                /** @var class-string $fullClass */
                return $fullClass;
            }
        }

        $fullClass = $namespace . '\\' . $className;

        if (class_exists($fullClass)) {
            /** @var class-string $fullClass */
            return $fullClass;
        }

        if (class_exists($className)) {
            /** @var class-string $className */
            return $className;
        }

        return null;
    }

    private function extractNamespace(string $code): string
    {
        if (preg_match('/namespace\s+([^;]+);/', $code, $matches)) {
            return trim($matches[1]);
        }

        return '';
    }

    /**
     * @return array<string, string>
     */
    private function extractUseStatements(string $code): array
    {
        $uses = [];

        if (preg_match_all('/use\s+([^;]+);/', $code, $matches)) {
            foreach ($matches[1] as $use) {
                $use = trim($use);

                if (preg_match('/(.+)\s+as\s+(\w+)$/', $use, $aliasMatch)) {
                    $uses[$aliasMatch[2]] = $aliasMatch[1];
                } else {
                    $parts = explode('\\', $use);
                    $shortName = end($parts);
                    $uses[$shortName] = $use;
                }
            }
        }

        return $uses;
    }
}

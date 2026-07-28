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
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

/**
 * Parses abort_if/abort_unless calls from route middleware and adds error responses.
 */
readonly class MiddlewareAbortsPipe implements PathItemPipe
{
    private const array ABORT_FUNCTIONS = ['abort_if', 'abort_unless', 'abort'];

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

        $aborts = $this->collectAbortsFromMiddlewares($route);

        if ($aborts === []) {
            return $next($context);
        }

        $byStatus = $this->groupByStatus($aborts);

        foreach ($byStatus as $status => $messages) {
            if (isset($context->operation->responses[(string) $status])) {
                continue;
            }

            if (count($messages) === 1) {
                $this->addSingleErrorResponse($context, $status, $messages[0]);
            } else {
                $this->addOneOfErrorResponse($context, $status, $messages);
            }
        }

        return $next($context);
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
     * @return array<int, array{status: int, message: string}>
     */
    private function collectAbortsFromMiddlewares(Route $route): array
    {
        $aborts = [];

        foreach ($route->gatherMiddleware() as $middleware) {
            $middlewareClass = $this->resolveMiddlewareClass($middleware);

            if ($middlewareClass === null) {
                continue;
            }

            $middlewareAborts = $this->parseAbortsFromMiddleware($middlewareClass);
            $aborts = [...$aborts, ...$middlewareAborts];
        }

        return $aborts;
    }

    /**
     * @return class-string|null
     */
    private function resolveMiddlewareClass(mixed $middleware): ?string
    {
        if (is_string($middleware)) {
            // Handle middleware with parameters like "throttle:60,1"
            $class = explode(':', $middleware)[0];

            if (class_exists($class)) {
                return $class;
            }
        }

        return null;
    }

    /**
     * @param class-string $middlewareClass
     * @return array<int, array{status: int, message: string}>
     */
    private function parseAbortsFromMiddleware(string $middlewareClass): array
    {
        try {
            $reflection = new ReflectionClass($middlewareClass);
            $fileName = $reflection->getFileName();

            if ($fileName === false || !file_exists($fileName)) {
                return [];
            }

            $code = file_get_contents($fileName);

            if ($code === false) {
                return [];
            }

            return $this->parseAbortCalls($code);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array<int, array{status: int, message: string}>
     */
    private function parseAbortCalls(string $code): array
    {
        $parser = (new ParserFactory())->createForHostVersion();

        try {
            $ast = $parser->parse($code);
        } catch (Throwable) {
            return [];
        }

        if ($ast === null) {
            return [];
        }

        $nodeFinder = new NodeFinder();
        $aborts = [];

        /** @var FuncCall[] $funcCalls */
        $funcCalls = $nodeFinder->findInstanceOf($ast, FuncCall::class);

        foreach ($funcCalls as $funcCall) {
            $abort = $this->extractAbortFromFuncCall($funcCall);

            if ($abort !== null) {
                $aborts[] = $abort;
            }
        }

        return $aborts;
    }

    /**
     * @return array{status: int, message: string}|null
     */
    private function extractAbortFromFuncCall(FuncCall $funcCall): ?array
    {
        if (!$funcCall->name instanceof Name) {
            return null;
        }

        $functionName = $funcCall->name->toString();

        if (!in_array($functionName, self::ABORT_FUNCTIONS, true)) {
            return null;
        }

        return match ($functionName) {
            'abort_if', 'abort_unless' => $this->extractFromAbortIfUnless($funcCall),
            'abort' => $this->extractFromAbort($funcCall),
        };
    }

    /**
     * Extract status and message from abort_if/abort_unless calls.
     * Format: abort_if($condition, $status, $message)
     *
     * @return array{status: int, message: string}|null
     */
    private function extractFromAbortIfUnless(FuncCall $funcCall): ?array
    {
        $args = $funcCall->getArgs();

        if (count($args) < 3) {
            return null;
        }

        $status = $this->extractStatusCode($args[1]);
        $message = $this->extractMessage($args[2]);

        if ($status === null || $message === null) {
            return null;
        }

        return ['status' => $status, 'message' => $message];
    }

    /**
     * Extract status and message from abort() calls.
     * Format: abort($status, $message)
     *
     * @return array{status: int, message: string}|null
     */
    private function extractFromAbort(FuncCall $funcCall): ?array
    {
        $args = $funcCall->getArgs();

        if (count($args) < 2) {
            return null;
        }

        $status = $this->extractStatusCode($args[0]);
        $message = $this->extractMessage($args[1]);

        if ($status === null || $message === null) {
            return null;
        }

        return ['status' => $status, 'message' => $message];
    }

    private function extractStatusCode(Arg $arg): ?int
    {
        $expr = $arg->value;

        // Direct integer: abort_if(..., 403, ...)
        if ($expr instanceof Int_) {
            return $expr->value;
        }

        // Class constant: abort_if(..., Response::HTTP_FORBIDDEN, ...)
        if ($expr instanceof ClassConstFetch && $expr->name instanceof Identifier) {
            $constName = $expr->name->toString();

            return $this->resolveHttpConstant($constName);
        }

        return null;
    }

    private function resolveHttpConstant(string $constName): ?int
    {
        $constantMap = [
            'HTTP_FORBIDDEN' => HttpResponse::HTTP_FORBIDDEN,
            'HTTP_UNAUTHORIZED' => HttpResponse::HTTP_UNAUTHORIZED,
            'HTTP_CONFLICT' => HttpResponse::HTTP_CONFLICT,
            'HTTP_NOT_FOUND' => HttpResponse::HTTP_NOT_FOUND,
            'HTTP_BAD_REQUEST' => HttpResponse::HTTP_BAD_REQUEST,
            'HTTP_UNPROCESSABLE_ENTITY' => HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
            'HTTP_INTERNAL_SERVER_ERROR' => HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
            'HTTP_SERVICE_UNAVAILABLE' => HttpResponse::HTTP_SERVICE_UNAVAILABLE,
        ];

        return $constantMap[$constName] ?? null;
    }

    private function extractMessage(Arg $arg): ?string
    {
        $expr = $arg->value;

        if ($expr instanceof String_) {
            return $expr->value;
        }

        if ($expr instanceof InterpolatedString) {
            return $this->extractInterpolatedString($expr);
        }

        return null;
    }

    private function extractInterpolatedString(InterpolatedString $node): string
    {
        $result = '';

        foreach ($node->parts as $part) {
            if ($part instanceof InterpolatedStringPart) {
                $result .= $part->value;
            } else {
                $result .= '{value}';
            }
        }

        return $result;
    }

    /**
     * @param array<int, array{status: int, message: string}> $aborts
     * @return array<int, list<string>>
     */
    private function groupByStatus(array $aborts): array
    {
        $byStatus = [];

        foreach ($aborts as $abort) {
            $byStatus[$abort['status']][] = $abort['message'];
        }

        return array_map(fn(array $messages): array => array_values(array_unique($messages)), $byStatus);
    }

    private function addSingleErrorResponse(PathItemContext $context, int $status, string $message): void
    {
        $schemaName = $this->schemaService->ensureErrorResponseByMessage($status, $message);

        $context->operation->responses->addResponse((string) $status, new Reference(['$ref' => '#/components/responses/' . $schemaName]));
    }

    /**
     * @param array<int, string> $messages
     */
    private function addOneOfErrorResponse(PathItemContext $context, int $status, array $messages): void
    {
        $schemaRefs = [];
        $descriptions = [];

        foreach ($messages as $message) {
            $schemaName = $this->schemaService->ensureErrorResponseByMessage($status, $message);
            $schemaRefs[] = new Reference(['$ref' => '#/components/schemas/' . $schemaName]);
            $descriptions[] = $message;
        }

        $oneOfSchema = new Schema([]);
        $oneOfSchema->oneOf = $schemaRefs;

        $mediaType = new MediaType([]);
        $mediaType->schema = $oneOfSchema;

        $response = new Response([]);
        $response->description = implode(' | ', $descriptions);
        $response->content = ['application/json' => $mediaType];

        $context->operation->responses->addResponse((string) $status, $response);
    }
}

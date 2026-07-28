<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\Builders;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;

/**
 * Resolves PHPStan types for AST nodes using PHPStan directly.
 *
 * Types are resolved inside processNodes callback (Fiber context)
 * and stored as node attributes for later retrieval.
 */
class PHPStanTypeResolver
{
    private const TYPE_ATTRIBUTE = 'phpstan_type';

    /** @var array<string, Stmt[]> */
    private array $decoratedStmtsCache = [];

    private NodeFinder $nodeFinder;

    public function __construct(
        private readonly NodeScopeResolver $nodeScopeResolver,
        private readonly ScopeFactory $scopeFactory,
    ) {
        $this->nodeFinder = new NodeFinder();
    }

    /**
     * Parse and decorate file with PHPStan types.
     *
     * @return Stmt[]
     */
    public function parseFile(string $filePath): array
    {
        $realPath = realpath($filePath);
        if ($realPath === false) {
            return [];
        }

        if (isset($this->decoratedStmtsCache[$realPath])) {
            return $this->decoratedStmtsCache[$realPath];
        }

        // Parse file with nikic/php-parser
        $parser = (new ParserFactory())->createForHostVersion();
        $code = file_get_contents($realPath);
        if ($code === false) {
            return [];
        }

        $stmts = $parser->parse($code);
        if ($stmts === null) {
            return [];
        }

        // Resolve names (namespaces, use statements)
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());
        $stmts = $traverser->traverse($stmts);

        // Decorate nodes with PHPStan types
        $stmts = $this->decorateWithTypes($realPath, $stmts);

        $this->decoratedStmtsCache[$realPath] = $stmts;

        return $stmts;
    }

    /**
     * Decorate AST nodes with PHPStan type information.
     *
     * Types are resolved inside processNodes callback (Fiber context)
     * and stored as attributes for later retrieval.
     *
     * @param Node[] $nodes
     * @return Stmt[]
     */
    private function decorateWithTypes(string $filePath, array $nodes): array
    {
        // Create initial scope for the file
        $scope = $this->scopeFactory->create(ScopeContext::create($filePath));

        /** @var Stmt[] $stmts */
        $stmts = collect($nodes)->filter(fn(Node $node): bool => $node instanceof Stmt)->all();

        // Process nodes and resolve types inside Fiber context
        $this->nodeScopeResolver->processNodes(
            $stmts,
            $scope,
            function (Node $node, Scope $scope): void {
                // Resolve type inside Fiber context and store as attribute
                if ($node instanceof Expr) {
                    $node->setAttribute(self::TYPE_ATTRIBUTE, $scope->getType($node));
                }
            },
        );

        return $stmts;
    }

    /**
     * Get PHPStan type for an expression node.
     */
    public function getType(Expr $expr): Type
    {
        $type = $expr->getAttribute(self::TYPE_ATTRIBUTE);

        if (!$type instanceof Type) {
            return new MixedType();
        }

        return $type;
    }

    /**
     * Get type description as string.
     */
    public function getTypeDescription(Expr $expr): string
    {
        return $this->getType($expr)->describe(VerbosityLevel::typeOnly());
    }

    /**
     * Check if expression type is an enum.
     */
    public function isEnum(Expr $expr): bool
    {
        $type = $this->getType($expr);

        if (!$type->isObject()->yes()) {
            return false;
        }

        $classNames = $type->getObjectClassNames();
        if ($classNames === []) {
            return false;
        }

        return enum_exists($classNames[0]);
    }

    /**
     * Get enum class name if expression is enum type.
     *
     * @return class-string|null
     */
    public function getEnumClassName(Expr $expr): ?string
    {
        $type = $this->getType($expr);

        if (!$type->isObject()->yes()) {
            return null;
        }

        $classNames = $type->getObjectClassNames();
        if ($classNames === []) {
            return null;
        }

        $className = $classNames[0];
        if (!enum_exists($className)) {
            return null;
        }

        return $className;
    }

    public function getNodeFinder(): NodeFinder
    {
        return $this->nodeFinder;
    }
}

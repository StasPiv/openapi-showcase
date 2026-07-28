<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi;

/**
 * Registry for schema name to class name mappings with optional metadata.
 *
 * Shared between ResourceSchemaBuilder (writes) and SchemaService (reads).
 */
class ClassMapRegistry
{
    /** @var array<string, class-string> */
    private array $map = [];

    /** @var array<string, string> */
    private array $descriptions = [];

    /** @var array<string, object> */
    private array $instances = [];

    /**
     * @param class-string $className
     */
    public function register(string $schemaName, string $className, ?string $description = null): void
    {
        $this->map[$schemaName] = $className;

        if ($description !== null) {
            $this->descriptions[$schemaName] = $description;
        }
    }

    /**
     * Register an object instance for schema generation.
     */
    public function registerInstance(string $schemaName, object $instance, ?string $description = null): void
    {
        $this->map[$schemaName] = $instance::class;
        $this->instances[$schemaName] = $instance;

        if ($description !== null) {
            $this->descriptions[$schemaName] = $description;
        }
    }

    /**
     * @return class-string|null
     */
    public function get(string $schemaName): ?string
    {
        return $this->map[$schemaName] ?? null;
    }

    public function getInstance(string $schemaName): ?object
    {
        return $this->instances[$schemaName] ?? null;
    }

    public function getDescription(string $schemaName): ?string
    {
        return $this->descriptions[$schemaName] ?? null;
    }

    public function has(string $schemaName): bool
    {
        return isset($this->map[$schemaName]);
    }
}

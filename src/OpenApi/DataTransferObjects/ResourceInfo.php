<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\DataTransferObjects;

/**
 * DTO for resource information extracted from controller attributes.
 */
readonly class ResourceInfo
{
    /**
     * @param class-string $class
     * @param class-string|null $extraMetaClass
     */
    public function __construct(
        public string $class,
        public bool $isCollection,
        public ?string $extraMetaClass = null,
    ) {}
}

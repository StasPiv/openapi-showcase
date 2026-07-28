<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\DataTransferObjects;

use cebe\openapi\spec\Operation;
use Knuckles\Camel\Output\OutputEndpointData;
use ReflectionFunctionAbstract;

final class PathItemContext
{
    /**
     * @param array<int, array{description: string, name: string, endpoints: mixed[]}> $groupedEndpoints
     */
    public function __construct(
        public Operation $operation,
        public readonly ReflectionFunctionAbstract $method,
        public readonly array $groupedEndpoints,
        public readonly OutputEndpointData $endpoint,
    ) {}
}

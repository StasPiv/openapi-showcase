<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\PathItemPipes;

use App\Support\Scribe\OpenApi\Contracts\PathItemPipe;
use App\Support\Scribe\OpenApi\DataTransferObjects\PathItemContext;
use Illuminate\Pipeline\Pipeline;

class PathItemPipeline
{
    /**
     * @param array<PathItemPipe> $pipes
     */
    public function __construct(
        private readonly Pipeline $pipeline,
        private readonly array $pipes,
    ) {}

    public function process(PathItemContext $context): PathItemContext
    {
        /** @var PathItemContext */
        return $this->pipeline
            ->send($context)
            ->through($this->pipes)
            ->thenReturn();
    }
}

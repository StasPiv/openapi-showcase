<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\Contracts;

use App\Support\Scribe\OpenApi\DataTransferObjects\PathItemContext;
use Closure;

interface PathItemPipe
{
    /**
     * @param Closure(PathItemContext): PathItemContext $next
     */
    public function handle(PathItemContext $context, Closure $next): PathItemContext;
}

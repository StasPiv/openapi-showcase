<?php

declare(strict_types=1);

namespace App\Support\Scribe\OpenApi\PathItemPipes;

use App\Support\Scribe\OpenApi\Contracts\PathItemPipe;
use App\Support\Scribe\OpenApi\DataTransferObjects\PathItemContext;
use Closure;

/**
 * Trims leading/trailing whitespace from endpoint descriptions.
 *
 * Fixes heredoc indentation issue where descriptions have extra leading spaces.
 */
readonly class TrimDescriptionPipe implements PathItemPipe
{
    public function handle(PathItemContext $context, Closure $next): PathItemContext
    {
        if (is_string($context->operation->description)) {
            $context->operation->description = trim($context->operation->description);
        }

        return $next($context);
    }
}

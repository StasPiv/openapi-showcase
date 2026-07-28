<?php

declare(strict_types=1);

namespace App\Support\Scribe\Attributes\Responses\Common;

use Attribute;
use Knuckles\Scribe\Attributes\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * 500 Internal Server Error
 */
#[Attribute(Attribute::IS_REPEATABLE | Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
final class ServerErrorResponse extends Response
{
    public function __construct()
    {
        parent::__construct(
            <<<'JSON'
            {
              "error": "Server Error",
              "message": "An unexpected error occurred."
            }
            JSON,
            HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
            'Internal server error'
        );
    }
}

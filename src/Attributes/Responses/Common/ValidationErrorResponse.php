<?php

declare(strict_types=1);

namespace App\Support\Scribe\Attributes\Responses\Common;

use Attribute;
use Knuckles\Scribe\Attributes\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * 422 Unprocessable Entity - Validation failed
 */
#[Attribute(Attribute::IS_REPEATABLE | Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
final class ValidationErrorResponse extends Response
{
    public function __construct()
    {
        parent::__construct(
            <<<'JSON'
            {
              "message": "The given data was invalid.",
              "errors": {
                "field": [
                  "The field is required."
                ]
              }
            }
            JSON,
            HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
            'Validation failed'
        );
    }
}

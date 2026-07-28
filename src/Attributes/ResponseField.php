<?php

declare(strict_types=1);

namespace App\Support\Scribe\Attributes;

use Attribute;

/**
 * Defines example and description for a response field in JsonResource.
 *
 * Usage:
 * #[ResponseField('consumerId', example: 'uuid-string', description: 'Consumer ID')]
 * #[ResponseField('currencyCode', example: 'SEK', description: 'Currency code')]
 * class DisputeResource extends JsonResource
 */
#[Attribute(Attribute::IS_REPEATABLE | Attribute::TARGET_CLASS)]
final readonly class ResponseField
{
    public function __construct(
        public string $name,
        public mixed $example = null,
        public ?string $description = null,
    ) {}
}

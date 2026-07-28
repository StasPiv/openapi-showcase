<?php

declare(strict_types=1);

namespace App\Support\Scribe\Strategies\BodyParameters;

use App\Support\TestData\SeededExamples;
use Knuckles\Scribe\Extracting\Strategies\BodyParameters\GetFromFormRequest;

/**
 * Strategy to use seeded examples for standard entity IDs in API documentation.
 * Automatically maps common ID field names to their seeded UUID values.
 */
class GetFromSeededExamples extends GetFromFormRequest
{
    /**
     * Map of field names to their seeded example values
     */
    private const array SEEDED_FIELDS = [
        'merchantId' => SeededExamples::MERCHANT_UUID,
        'saleProfileId' => SeededExamples::SALE_PROFILE_UUID,
        'evaluationId' => SeededExamples::EVALUATION_UUID,
        'consumerId' => SeededExamples::CONSUMER_ID,
        'purchaseId' => SeededExamples::PURCHASE_UUID,
        'disputeId' => SeededExamples::DISPUTE_UUID,
        'relationUid' => SeededExamples::RELATION_UID,
    ];

    /**
     * @param array<string, mixed> $parameterData
     */
    protected function getParameterExample(array $parameterData): mixed
    {
        // If this field name matches a known seeded field, return its seeded example
        $name = is_string($parameterData['name']) ? $parameterData['name'] : '';

        if (isset(self::SEEDED_FIELDS[$name])) {
            return self::SEEDED_FIELDS[$name];
        }

        // Otherwise use parent logic
        return parent::getParameterExample($parameterData);
    }
}

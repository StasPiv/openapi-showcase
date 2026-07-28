<?php

declare(strict_types=1);

namespace App\Support\Scribe\Strategies\QueryParameters;

use App\Rules\ArrayOf;
use App\Rules\NestedRequest;
use Knuckles\Scribe\Extracting\Strategies\QueryParameters\GetFromFormRequest;

/**
 * Custom GetFromFormRequest that excludes fields with NestedRequest/ArrayOf rules.
 *
 * This prevents duplicate entries in HTML docs where both "filter: string"
 * and "filter.status", "filter.from" etc. would appear.
 */
class GetFromFormRequestWithoutNested extends GetFromFormRequest
{
    /**
     * @param array<string, mixed> $validationRules
     * @param array<string, mixed> $customParameterData
     * @return array<string, mixed>
     */
    public function getParametersFromValidationRules(array $validationRules, array $customParameterData = []): array
    {
        // Filter out fields that use NestedRequest or ArrayOf rules
        $filteredRules = array_filter(
            $validationRules,
            fn($rules) => !$this->hasNestedRequestRule($rules)
        );

        /** @var array<string, mixed> */
        return parent::getParametersFromValidationRules($filteredRules, $customParameterData);
    }

    private function hasNestedRequestRule(mixed $rules): bool
    {
        $normalizedRules = is_array($rules)
            ? $rules
            : (is_string($rules) ? explode('|', $rules) : [$rules]);

        foreach ($normalizedRules as $rule) {
            if ($rule instanceof NestedRequest || $rule instanceof ArrayOf) {
                return true;
            }
        }

        return false;
    }
}

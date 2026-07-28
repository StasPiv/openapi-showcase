<?php

declare(strict_types=1);

namespace App\Support\Scribe\Strategies\BodyParameters;

use Knuckles\Scribe\Extracting\Strategies\BodyParameters\GetFromFormRequest;

/**
 * Strategy to extract documentation from custom ValidationRule classes with docs() method
 */
class GetFromCustomValidationRule extends GetFromFormRequest
{
    /**
     * @param array<string, mixed> $parameterData
     */
    protected function processRuleObject(mixed $rule, array &$parameterData): void
    {
        if (!is_object($rule)) {
            return;
        }

        // Call parent first to handle invokable rules
        if (method_exists($rule, 'invokable')) {
            $rule = $rule->invokable();
        }

        if (!is_object($rule)) {
            return;
        }

        // Check if this is a ValidationRule with docs() method
        if (method_exists($rule, 'docs')) {
            /** @var array<string, mixed> $customData */
            $customData = $rule->docs();

            // Handle description - replace instead of appending
            if (isset($customData['description'])) {
                $parameterData['description'] = $customData['description'];
            }

            // Handle example - set both example and setter
            if (isset($customData['example'])) {
                $parameterData['setter'] = fn() => $customData['example'];
            } elseif (isset($customData['setter'])) {
                $parameterData['setter'] = $customData['setter'];
            }

            // Use array_replace instead of array_merge to OVERWRITE existing keys
            $otherData = array_diff_key($customData, array_flip(['description', 'example', 'setter']));
            $parameterData = array_replace($parameterData, $otherData);
        }
    }
}

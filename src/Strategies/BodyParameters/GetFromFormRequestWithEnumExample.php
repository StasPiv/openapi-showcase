<?php

declare(strict_types=1);

namespace App\Support\Scribe\Strategies\BodyParameters;

use BackedEnum;
use Knuckles\Scribe\Extracting\Strategies\BodyParameters\GetFromFormRequest;
use ReflectionClass;

/**
 * Custom strategy that uses the first enum value as example instead of random
 */
class GetFromFormRequestWithEnumExample extends GetFromFormRequest
{
    /**
     * @param array<string, mixed> $parameterData
     * @param array<string, mixed> $allParameters
     */
    protected function processEnumValidationRule(mixed $rule, array &$parameterData, array $allParameters = []): void
    {
        if (!is_object($rule)) {
            return;
        }

        $property = (new ReflectionClass($rule))->getProperty('type');
        $property->setAccessible(true);
        $enumClass = $property->getValue($rule);

        assert(is_string($enumClass) && is_subclass_of($enumClass, BackedEnum::class));
        $cases = array_map(fn(BackedEnum $case) => $case->value, $enumClass::cases());
        $parameterData['type'] = gettype($cases[0]);
        $parameterData['enumValues'] = $cases;
        // Use first enum value as example
        $parameterData['example'] = $cases[0];
        // Also set setter for consistency
        $parameterData['setter'] = fn() => $cases[0];
    }
}

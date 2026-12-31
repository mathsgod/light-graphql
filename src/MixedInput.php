<?php

declare(strict_types=1);

namespace Light\GraphQL;

use GraphQL\Attribute\ScalarType;
use GraphQL\Schema\StructuredScalar;

/** JSON values for explicit mixed input fields and mixed[] list items. */
#[ScalarType('mixed')]
final class MixedInput implements StructuredScalar
{
    public function parseValue(mixed $value): mixed
    {
        if (!is_array($value) && !is_string($value) && !is_bool($value) && !is_int($value)
            && !(is_float($value) && is_finite($value))) {
            throw new \InvalidArgumentException('Expected a JSON value');
        }
        return $value;
    }

    public function serialize(mixed $value): never
    {
        throw new \LogicException('The mixed scalar is input only.');
    }
}

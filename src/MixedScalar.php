<?php

declare(strict_types=1);

namespace Light\GraphQL;

use GraphQL\Attribute\ScalarType;
use GraphQL\Schema\StructuredScalar;

/** JSON values for Light inputs and results. */
#[ScalarType('mixed')]
final class MixedScalar implements StructuredScalar
{
    public function parseValue(mixed $value): mixed
    {
        if (!is_array($value) && !is_string($value) && !is_bool($value) && !is_int($value)
            && !(is_float($value) && is_finite($value))) {
            throw new \InvalidArgumentException('Expected a JSON value');
        }
        return $value;
    }

    public function serialize(mixed $value): mixed
    {
        return $value instanceof \stdClass ? $value : $this->parseValue($value);
    }
}

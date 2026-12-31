<?php

declare(strict_types=1);

namespace Light\GraphQL\Attribute;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_PROPERTY)]
final readonly class FailWith
{
    public mixed $value;

    public function __construct(mixed $value)
    {
        // The framework also uses #[FailWith(['value' => null])].
        $this->value = is_array($value) && array_key_exists('value', $value) ? $value['value'] : $value;
    }
}

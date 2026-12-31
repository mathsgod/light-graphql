<?php

declare(strict_types=1);

namespace Light\GraphQL\Attribute;

#[\Attribute(\Attribute::TARGET_PARAMETER)]
final readonly class LoadModel
{
    public function __construct(public string $id = 'id')
    {
        if (!preg_match('/^(?!__)[_a-zA-Z][_a-zA-Z0-9]*$/D', $id)) {
            throw new \InvalidArgumentException('LoadModel requires a valid GraphQL argument name.');
        }
    }
}

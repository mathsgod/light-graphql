<?php

declare(strict_types=1);

namespace Light\GraphQL\Attribute;

#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class Paginate
{
    public function __construct(public string $type, public int $defaultLimit = 20, public int $maxLimit = 100)
    {
        if ($defaultLimit < 1 || $defaultLimit > $maxLimit) {
            throw new \LogicException('Invalid pagination limits');
        }
    }
}

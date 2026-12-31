<?php

declare(strict_types=1);

namespace Light\GraphQL\Attribute;

#[\Attribute(\Attribute::TARGET_PARAMETER)]
final readonly class Autowire
{
    public function __construct(public ?string $identifier = null) {}
}

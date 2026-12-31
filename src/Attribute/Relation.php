<?php

declare(strict_types=1);

namespace Light\GraphQL\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class Relation
{
    public function __construct(public string $name, public string $type, public string $localKey, public string $foreignKey, public bool $many = false) {}
}

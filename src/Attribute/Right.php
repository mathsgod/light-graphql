<?php

declare(strict_types=1);

namespace Light\GraphQL\Attribute;

use GraphQL\Schema\{FieldConfiguration, FieldConfigurator};
use Light\GraphQL\Security\{AccessCheck, Denial};

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
final readonly class Right implements FieldConfigurator
{
    public function __construct(public string $name)
    {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('Right requires a permission name.');
        }
    }

    public function configure(FieldConfiguration $field): void
    {
        $field->middleware(AccessCheck::class, [$this->name, Denial::fallback($field)]);
    }
}

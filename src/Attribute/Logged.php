<?php

declare(strict_types=1);

namespace Light\GraphQL\Attribute;

use GraphQL\Schema\{FieldConfiguration, FieldConfigurator};
use Light\GraphQL\Security\{AccessCheck, Denial};

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_PROPERTY)]
final class Logged implements FieldConfigurator
{
    public function configure(FieldConfiguration $field): void
    {
        $field->middleware(AccessCheck::class, [null, Denial::fallback($field)], prepend: true);
    }
}

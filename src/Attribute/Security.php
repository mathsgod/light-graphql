<?php

declare(strict_types=1);

namespace Light\GraphQL\Attribute;

use GraphQL\Schema\{FieldConfiguration, FieldConfigurator};
use Light\GraphQL\Security\{Denial, ExpressionCheck};

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
final readonly class Security implements FieldConfigurator
{
    public function __construct(
        public string $expression,
        public mixed $failWith = Denial::Raise,
        public string $message = 'Access denied.',
    ) {}

    public function configure(FieldConfiguration $field): void
    {
        ExpressionCheck::validate($this->expression, $field->member);
        $field->middleware(ExpressionCheck::class, [
            $this->expression, Denial::fallback($field, $this->failWith), $this->message,
        ]);
    }
}

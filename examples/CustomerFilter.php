<?php

declare(strict_types=1);

namespace Examples;

use GraphQL\Attribute\Input;
use Light\Db\Query;

enum CustomerOrder: string
{
    case ID = 'id';
    case NAME = 'name';
}

#[Input]
final readonly class CustomerFilter
{
    public function __construct(public ?string $name = null, public ?int $age = null) {}

    public function apply(Query $query): Query
    {
        foreach (['name', 'age'] as $property) {
            if ($this->$property !== null) {
                $query = $query->where([$property => $this->$property]);
            }
        }
        return $query;
    }
}

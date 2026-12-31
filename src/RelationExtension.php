<?php

declare(strict_types=1);

namespace Light\GraphQL;

use GraphQL\DataLoader\BatchLoader;
use GraphQL\Schema\{Builder, SchemaExtension};
use Light\GraphQL\Attribute\Relation;

final class RelationExtension extends SchemaExtension implements BatchLoader
{
    public function __construct(private readonly ?\Closure $fetchRows = null) {}

    public function onType(Builder $builder, \ReflectionClass $class, string $name): void
    {
        foreach ($class->getAttributes(Relation::class) as $attribute) {
            $relation = $attribute->newInstance();
            $target = $builder->outputType($relation->type);
            $type = $relation->many ? "[$target!]!" : $target;
            $builder->batchField($name, $relation->name, $type, $this, get_object_vars($relation));
        }
    }

    public function key(object $parent, array $options): string|int|null
    {
        return $parent->{$options['localKey']};
    }

    public function fetch(array $keys, mixed $context, array $options): iterable
    {
        if (!$this->fetchRows) {
            throw new \LogicException('Configure a relation loader');
        }
        $relation = new Relation(...$options);
        foreach (($this->fetchRows)($relation, $keys, $context) as $row) {
            yield $row->{$relation->foreignKey} => $row;
        }
    }
}

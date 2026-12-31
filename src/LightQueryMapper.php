<?php

declare(strict_types=1);

namespace Light\GraphQL;

use GraphQL\Schema\{Builder, QueryMapping, SchemaExtension};
use Light\Db\Query;

/** Light DB Query is generic, so the model must be supplied explicitly. */
final class LightQueryMapper extends SchemaExtension
{
    /** @param array<class-string, array<string, class-string>> $models Controller => method => model */
    public function __construct(private readonly array $models) {}

    public function mapQuery(Builder $builder, \ReflectionMethod $method): ?QueryMapping
    {
        $model = $this->models[$method->getDeclaringClass()->name][$method->name] ?? null;
        if ($model === null) {
            return null;
        }
        $return = $method->getReturnType();
        if (!$return instanceof \ReflectionNamedType || $return->getName() !== Query::class) {
            throw new \LogicException('Light query mapping requires a Light DB Query return type');
        }
        $name = $builder->outputType($model);
        return new QueryMapping("[$name!]" . ($return->allowsNull() ? '' : '!'));
    }
}

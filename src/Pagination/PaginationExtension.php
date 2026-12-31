<?php

declare(strict_types=1);

namespace Light\GraphQL\Pagination;

use GraphQL\Attribute\Complexity;
use GraphQL\Exception\UserError;
use GraphQL\Middleware\FieldRequest;
use GraphQL\Schema\{Builder, QueryMapping, SchemaExtension};
use Light\GraphQL\Attribute\Paginate;

final class PaginationExtension extends SchemaExtension
{
    public function mapQuery(Builder $builder, \ReflectionMethod $method): ?QueryMapping
    {
        $attribute = $method->getAttributes(Paginate::class)[0] ?? null;
        if (!$attribute) {
            return null;
        }
        $config = $attribute->newInstance();
        $item = $builder->outputType($config->type);
        $type = $item . 'Paginator';
        $builder->object($type, Page::class, [
            'items' => "[$item!]!", 'page' => 'Int!', 'perPage' => 'Int!',
            'total' => 'Int!', 'lastPage' => 'Int!', 'hasMore' => 'Boolean!',
        ]);
        return new QueryMapping($type . '!', [
            'page' => ['type' => 'Int!', 'default' => 1],
            'limit' => ['type' => 'Int!', 'default' => $config->defaultLimit],
        ], ['maxLimit' => $config->maxLimit], new Complexity(multiplier: 'limit', listField: 'items'));
    }

    public function validateArguments(array $arguments, array $options): void
    {
        if ($arguments['page'] < 1 || $arguments['limit'] < 1 || $arguments['limit'] > $options['maxLimit']) {
            throw new UserError('Invalid pagination arguments');
        }
    }

    public function complete(mixed $result, FieldRequest $request, array $options, int $maxResultNodes): Page
    {
        return new Page($result, $request->arguments['page'], $request->arguments['limit'], $maxResultNodes);
    }
}

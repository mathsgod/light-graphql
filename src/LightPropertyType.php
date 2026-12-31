<?php

declare(strict_types=1);

namespace Light\GraphQL;

use Light\Db\{Database,Model};

/** Optional bridge for explicitly exposed Light model properties. */
final readonly class LightPropertyType
{
    public function __construct(private Database $db) {}

    public function __invoke(string $class, string $property): ?string
    {
        if (!is_subclass_of($class, Model::class)) {
            return null;
        }
        $mapping = $this->db->metadata($class);
        $column = $mapping->columns[$property] ?? null;
        if (!$column || isset($mapping->converters[$property])) {
            return null;
        }
        $type = strtolower($column->type);
        $scalar = match (true) {
            $mapping->keys === [$property] => 'ID',
            $column->boolean, (bool) preg_match('/\b(bool|boolean)\b/', $type) => 'Boolean',
            (bool) preg_match('/^(tinyint|smallint|mediumint|int|integer)\b/', $type) => 'Int',
            (bool) preg_match('/^(float|double|real)\b/', $type) => 'Float',
            (bool) preg_match('/^(varchar|char|text|date|datetime|timestamp|decimal)\b/', $type) => 'String',
            default => null,
        };
        return $scalar === null ? null : $scalar . ($column->nullable && !$column->primary ? '' : '!');
    }
}

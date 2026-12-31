<?php

declare(strict_types=1);

namespace Light\GraphQL;

use GraphQL\Server;
use Light\Db\Database;
use Light\GraphQL\Attribute\Relation;
use Light\GraphQL\Pagination\PaginationExtension;
use Light\GraphQL\Parameters\LightParameters;

final class Engine
{
    public static function configure(Server $server, ?\Closure $relationLoader = null, ?Database $database = null): Server
    {
        return self::bindings($server, $database)
            ->extendSchema(new PaginationExtension())
            ->extendSchema(new RelationExtension($relationLoader));
    }

    /** @internal Install controller bindings on a supplied engine without replacing its extensions. */
    public static function bindings(Server $server, ?Database $database = null): Server
    {
        if (!$server->hasParameterResolver(LightParameters::class)) {
            $inputs = new InputMapper();
            $server->registerParameterResolver(new LightParameters($database))
                ->registerScalar(MixedInput::class, new MixedInput())
                ->registerTypeMapper($inputs)
                ->extendSchema($inputs)
                ->extendSchema(new AttributeValidation());
        }
        return $server;
    }

    public static function database(
        Database $db,
        array $models = [],
        ?\Closure $relationLoader = null,
        int $maxComplexity = Server::DEFAULT_MAX_COMPLEXITY,
    ): Server {
        $mapper = new LightPropertyType($db);
        $relationLoader ??= static fn(Relation $r, array $keys) =>
            $r->type::on($db)->query()->whereIn($r->foreignKey, $keys);
        return self::configure(new Server(propertyType: $mapper(...), maxComplexity: $maxComplexity), $relationLoader, $db)
            ->extendSchema(new LightQueryMapper($models));
    }
}

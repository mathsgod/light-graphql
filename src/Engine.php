<?php

declare(strict_types=1);

namespace Light\GraphQL;

use GraphQL\Schema\NamingStrategy;
use GraphQL\Server;
use Light\Db\Database;
use Light\GraphQL\Attribute\Relation;
use Light\GraphQL\Pagination\PaginationExtension;
use Light\GraphQL\Parameters\LightParameters;
use Psr\EventDispatcher\EventDispatcherInterface;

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
        $server->useDefaultNamingStrategy(new GetterNamingStrategy());
        if (!$server->hasParameterResolver(LightParameters::class)) {
            $inputs = new InputMapper();
            $server->registerParameterResolver(new LightParameters($database))
                ->registerScalar(MixedScalar::class, new MixedScalar())
                ->registerTypeMapper($inputs)
                ->extendSchema($inputs)
                ->extendSchema(new AttributeValidation());
        }
        return $server;
    }

    /** @param array<class-string, array<string, class-string>> $models */
    public static function database(
        Database $db,
        array $models = [],
        ?\Closure $relationLoader = null,
        int $maxComplexity = Server::DEFAULT_MAX_COMPLEXITY,
        ?NamingStrategy $namingStrategy = null,
        ?EventDispatcherInterface $eventDispatcher = null,
    ): Server {
        $mapper = new LightPropertyType($db);
        $relationLoader ??= static fn(Relation $r, array $keys) =>
            $r->type::on($db)->query()->whereIn($r->foreignKey, $keys);
        $server = new Server(
            propertyType: $mapper(...),
            maxComplexity: $maxComplexity,
            namingStrategy: $namingStrategy,
            eventDispatcher: $eventDispatcher,
        );
        return self::configure($server, $relationLoader, $db)
            ->extendSchema(new LightQueryMapper($models));
    }
}

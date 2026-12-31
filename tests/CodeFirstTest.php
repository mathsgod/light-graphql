<?php

declare(strict_types=1);

namespace Tests\LightCodeFirst;

use GraphQL\Attribute\{Argument, Deprecated, Description, Field, Input, Mutation, OneOf, Query, Type};
use GraphQL\Schema\NamingStrategy;
use GraphQL\Server as Core;
use Laminas\Diactoros\ServerRequest;
use Light\GraphQL\Attribute\{Autowire, Paginate};
use Light\GraphQL\{Engine, Server};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

#[Input, OneOf]
final class Lookup
{
    #[Field] public ?int $id = null;
    #[Field] public ?string $name = null;
}

#[Type, Description('System user')]
#[Field(name: 'result', outputType: 'mixed!', description: 'Latest result')]
final class User
{
    #[Field] public mixed $metadata = ['score' => 0];
    #[Field] public string $isProperty = 'unchanged';

    public function __get(string $name): mixed { return ['result' => ['ok' => true]][$name]; }

    #[Field]
    public function getName(): string { return 'Ada'; }

    #[Field]
    public function isActive(): bool { return true; }

    #[Field(name: 'legacyName'), Deprecated('Use name')]
    public function getOldName(): string { return 'A'; }

    #[Field(outputType: '[mixed]')]
    public function getSessions(#[Autowire] ContainerInterface $container): array
    {
        return [['id' => 0, 'expired' => false], null, [1, 2]];
    }

    #[Field(outputType: '[String]')]
    public function getCustomFieldModels(): array { return ['User', 'Order']; }

    #[Field(outputType: 'mixed!')]
    public function getSettings() { return ['dark' => false]; }

    #[Field]
    public function getURLValue(): string { return '/user'; }

    #[Field]
    public function issue(): string { return 'ok'; }
}

final class Directory
{
    #[Query]
    public function getUser(): User { return new User(); }

    #[Query, Paginate(User::class)]
    public function getUsers(): array { return [new User()]; }

    #[Query(outputType: 'mixed')]
    public function getPageViews(): array { return ['found' => false, 'page' => null, 'items' => [], 'params' => new \stdClass()]; }

    #[Query(name: 'custom', type: '[mixed!]!')]
    public function getValues(): array { return [0, 3.5, false, 'ok', ['info' => ['count' => 3]]]; }

    #[Query]
    public function getStatus(): mixed { return false; }

    #[Query]
    public function getaway(): string { return 'away'; }

    #[Mutation(outputType: 'mixed!')]
    public function getRecord(#[Argument(name: 'by', description: 'Lookup key')] Lookup $key): array
    {
        return ['id' => $key->id, 'name' => $key->name];
    }

    #[Mutation(type: 'mixed')]
    public function echoValue(#[Argument(type: 'mixed')] mixed $value): mixed { return $value; }
}

final class CodeFirstTest extends TestCase
{
    public function testGetterNamesExplicitNamesJsonAndPagination(): void
    {
        $server = (new Server())->registerController(Directory::class);
        $result = $server->executeQuery(<<<'GQL'
            {
              user { name active legacyName sessions customFieldModels settings urlValue issue metadata isProperty result }
              users(limit:1) { items { name } total }
              custom status getaway
            }
            GQL);
        self::assertSame(['data' => [
            'user' => [
                'name' => 'Ada', 'active' => true, 'legacyName' => 'A',
                'sessions' => [['id' => 0, 'expired' => false], null, [1, 2]],
                'customFieldModels' => ['User', 'Order'], 'settings' => ['dark' => false],
                'urlValue' => '/user', 'issue' => 'ok', 'metadata' => ['score' => 0], 'isProperty' => 'unchanged',
                'result' => ['ok' => true],
            ],
            'users' => ['items' => [['name' => 'Ada']], 'total' => 1],
            'custom' => [0, 3.5, false, 'ok', ['info' => ['count' => 3]]],
            'status' => false, 'getaway' => 'away',
        ]], $result->toArray());
        self::assertTrue($server->executeQuery('{getUser{name}}')->hasErrors());
        self::assertTrue($server->executeQuery('{user{getName}}')->hasErrors());
        self::assertTrue($server->executeQuery('{pageViews{items}}')->hasErrors());
        $sdl = $server->getEngine()->schema()->toSDL();
        foreach (['scalar mixed', 'pageViews: mixed', 'sessions: [mixed]', 'customFieldModels: [String]', 'settings: mixed!',
            'custom: [mixed!]!', 'status: mixed', 'metadata: mixed', 'input LookupInput @oneOf', 'by: LookupInput!',
            "\"Latest result\"\n  result: mixed!"] as $part) {
            self::assertStringContainsString($part, $sdl);
        }
    }

    public function testHttpAndCompiledEngineUseSameNamesAndJsonShapes(): void
    {
        $source = (new Server())->registerController(Directory::class);
        $file = tempnam(sys_get_temp_dir(), 'schema');
        try {
            $source->getEngine()->compile($file);
            $server = (new Server(engine: Engine::configure(new Core())))->registerController(Directory::class);
            $server->getEngine()->load($file);
            $request = (new ServerRequest())->withParsedBody(['query' => '{pageViews user{name}}']);
            self::assertSame('{"data":{"pageViews":{"found":false,"page":null,"items":[],"params":{}},"user":{"name":"Ada"}}}',
                (string) $server->handle($request)->getBody());
            $query = 'mutation($f:LookupInput!){record(by:$f)}';
            self::assertSame(['record' => ['id' => 5, 'name' => null]], $server->executeQuery($query, ['f' => ['id' => 5]])->data);
            self::assertTrue($server->executeQuery($query, ['f' => ['id' => 1, 'name' => null]])->hasErrors());
            self::assertSame(['echoValue' => ['items' => [null, ['on' => false]]]],
                $server->executeQuery('mutation{echoValue(value:{items:[null,{on:false}]})}')->data);
            self::assertSame(['echoValue' => null], $server->executeQuery('mutation{echoValue(value:null)}')->data);
            self::assertSame(['__type' => ['kind' => 'SCALAR']], $server->executeQuery('{__type(name:"mixed"){kind}}')->data);
        } finally {
            unlink($file);
        }
    }

    public function testFrameworkMixedInputsAndOutputsWorkWithAnExistingCoreServer(): void
    {
        $server = (new Server(engine: new Core()))->registerController(new class {
            #[Query] public function getValue(mixed $value): mixed { return $value; }

            /** @param mixed $data */
            #[Mutation(outputType: 'mixed')]
            public function createRecord(string $model, $data): array { return [$model, $data]; }
        });
        self::assertSame(['value' => ['a' => 1]], $server->executeQuery('{value(value:{a:1})}')->data);
        self::assertSame(['createRecord' => ['User', ['active' => false]]],
            $server->executeQuery('mutation{createRecord(model:"User",data:{active:false})}')->data);
    }

    public function testCustomStrategiesOverrideLightDefaultsOnBothEntryPoints(): void
    {
        $identity = new class implements NamingStrategy {
            public function fieldName(\ReflectionMethod $method): string { return $method->name; }
        };
        foreach ([new Server(namingStrategy: $identity), new Server(engine: Engine::configure(new Core(namingStrategy: $identity)))] as $server) {
            $server->registerController(Directory::class);
            self::assertSame(['getUser' => ['getName' => 'Ada', 'isActive' => true, 'legacyName' => 'A']],
                $server->executeQuery('{getUser{getName isActive legacyName}}')->data);
        }
        $this->expectException(\InvalidArgumentException::class);
        new Server(engine: new Core(), namingStrategy: $identity);
    }

    public function testGetterCollisionIsDetectedAtSchemaBuild(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Duplicate field Query.user');
        Engine::configure(new Core())->register(new class {
            #[Query] public function user(): int { return 1; }
            #[Query] public function getUser(): int { return 2; }
        })->schema();
    }

    public function testUnsupportedJsonResultsAreMaskedAndNonNullPropagates(): void
    {
        $server = Engine::configure(new Core())->register(new class {
            #[Query] public function secret(): mixed { return ['nested' => new User()]; }
            #[Query] public function invalid(): mixed { return [INF]; }
            #[Query] public function model(): mixed { return new class extends \stdClass { public string $privateData = 'hidden'; }; }
            #[Query] public function ok(): mixed { return 0; }
            #[Query(type: 'mixed!')] public function required(): mixed { return null; }
        });
        $result = $server->execute('{secret invalid ok}');
        self::assertSame(['secret' => null, 'invalid' => null, 'ok' => 0], $result->data);
        self::assertSame([['secret'], ['invalid']], array_column($result->errors, 'path'));
        self::assertSame(['Internal server error', 'Internal server error'], array_column($result->errors, 'message'));
        self::assertSame(['model' => null], $server->execute('{model}')->data);
        $required = $server->execute('{required}');
        self::assertNull($required->data);
        self::assertSame('Expected mixed!', $required->errors[0]['message']);
    }

    public function testNestedResultsAreBoundedByTheEngineBudget(): void
    {
        $controller = new class {
            #[Query(type: 'mixed')] public function value(): array { return ['a' => (object) ['b' => [1, null]]]; }
            #[Query(type: 'mixed')] public function cycle(): object { $data = new \stdClass(); $data->self = $data; return $data; }
        };
        $small = Engine::configure(new Core(maxResultNodes: 4))->register($controller);
        $normal = Engine::configure(new Core(maxResultNodes: 5))->register($controller);
        self::assertSame([['message' => 'Result too large', 'path' => ['value']]], $small->execute('{value}')->errors);
        self::assertSame([], $normal->execute('{value}')->errors);
        self::assertSame('Result too large', Engine::configure(new Core())->register($controller)->execute('{cycle}')->errors[0]['message']);
    }

    public function testPlainCoreDoesNotRegisterLightMixed(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unknown output type mixed');
        (new Core())->register(new class {
            #[Query(type: 'mixed')] public function value(): array { return []; }
        })->schema();
    }
}

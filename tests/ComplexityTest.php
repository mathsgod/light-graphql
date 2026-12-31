<?php

declare(strict_types=1);

namespace Tests\Complexity;

use GraphQL\Attribute\{Complexity, Field, Query, Type};
use GraphQL\Server as Core;
use Laminas\Diactoros\ServerRequest;
use Light\GraphQL\Attribute\Paginate;
use Light\GraphQL\{Engine, Server};
use PHPUnit\Framework\TestCase;

#[Type]
final class Contact
{
    #[Field]
    public int $id = 1;
    #[Field]
    public string $name = 'Ada';
    #[Field, Complexity(cost: 4)]
    public string $address = 'HK';
}

final class Contacts
{
    public int $calls = 0;

    #[Query, Paginate(Contact::class, defaultLimit: 3, maxLimit: 100)]
    public function contacts(): array
    {
        ++$this->calls;
        return [new Contact()];
    }

    #[Query, Complexity(cost: 5), Paginate(Contact::class, defaultLimit: 2)]
    public function directory(): array
    {
        ++$this->calls;
        return [new Contact()];
    }
}

final class ComplexityTest extends TestCase
{
    public function testPaginationWeightsRowsAndCountsMetadataOnce(): void
    {
        $controller = new Contacts();
        $server = (new Server(maxComplexity: 8))->registerController($controller);
        self::assertSame(8, $server->calculateComplexity('{contacts{items{id name}}}'));
        self::assertSame(3, $server->calculateComplexity('{contacts(limit:100){page total}}'));
        self::assertSame(23, $server->calculateComplexity('{contacts(limit:10){items{id name} total}}'));
        self::assertSame(14, $server->calculateComplexity('{directory{items{address}}}'));
        self::assertSame(0, $controller->calls);
        $rejected = $server->executeQuery('{contacts(limit:4){items{id name}}}');
        self::assertSame(10, $rejected->complexity);
        self::assertTrue($rejected->hasErrors());
        self::assertSame(0, $controller->calls);
        $allowed = $server->executeQuery('{contacts{items{id name}}}');
        self::assertSame(8, $allowed->complexity);
        self::assertSame(['contacts' => ['items' => [['id' => 1, 'name' => 'Ada']]]], $allowed->data);
        self::assertSame(1, $controller->calls);
    }

    public function testVariableLimitsFragmentsAliasesAndSkippedItemsThroughHttp(): void
    {
        $controller = new Contacts();
        $server = (new Server(maxComplexity: 9))->registerController($controller);
        $query = <<<'GQL'
            query Page($n:Int!, $include:Boolean!) {
                page:contacts(limit:$n) {
                    ...Rows @include(if:$include)
                    total
                }
            }
            fragment Rows on ContactPaginator {rows:items{id name}}
            GQL;
        $request = (new ServerRequest())->withParsedBody([
            'query' => $query, 'operationName' => 'Page', 'variables' => ['n' => 4, 'include' => true],
        ]);
        $body = json_decode((string) $server->handle($request)->getBody(), true);
        self::assertSame(['errors' => [['message' => 'Operation too large']]], $body);
        self::assertSame(0, $controller->calls);
        self::assertSame(11, $server->calculateComplexity($query, ['n' => 4, 'include' => true], 'Page'));
        self::assertSame(2, $server->calculateComplexity($query, ['n' => 4, 'include' => false], 'Page'));
        self::assertSame(9, $server->calculateComplexity('{contacts{a:items{id} b:items{id}}}'));
        self::assertSame(8, $server->calculateComplexity('{contacts{items{id} items{name}}}'));
        self::assertSame(3, $server->calculateComplexity('{contacts(limit:1){items{id}}}'));
        self::assertSame(0, $controller->calls);
    }

    public function testCacheAndCustomEngineEnforceBothLimits(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'page');
        $controller = new Contacts();
        try {
            $source = (new Server())->registerController(new Contacts());
            $source->getEngine()->compile($file);
            $server = (new Server(engine: Engine::configure(new Core(maxComplexity: 13))))
                ->registerController($controller);
            $server->getEngine()->load($file);
            $result = $server->executeQuery('{directory{items{address}}}');
            self::assertTrue($result->hasErrors());
            self::assertSame(14, $result->complexity);
            $invalid = $server->executeQuery('{contacts(limit:101){page}}');
            self::assertSame('Invalid pagination arguments', $invalid->errors[0]['message']);
            self::assertNull($invalid->complexity);
            self::assertSame(0, $controller->calls);
            self::assertSame(1, $server->executeQuery('{contacts(limit:100){page}}')->data['contacts']['page']);
        } finally {
            unlink($file);
        }
    }

    public function testCustomEngineLimitCannotBeSilentlyReplaced(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Server(engine: new Core(), maxComplexity: 42);
    }

    public function testCustomMultiplierCannotReplaceThePaginationLimit(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Conflicting complexity multiplier');
        (new Server())->registerController(new class {
            #[Query, Paginate(Contact::class), Complexity(multiplier: 'page')]
            public function contacts(): array
            {
                return [];
            }
        })->getEngine()->schema();
    }
}

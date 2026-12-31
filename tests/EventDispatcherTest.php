<?php

declare(strict_types=1);

namespace Tests\Dispatch;

use GraphQL\Attribute\Query;
use GraphQL\Event\{ExecutionCompleted, ExecutionFailed, QueryParsed};
use GraphQL\Server as Core;
use Laminas\Diactoros\ServerRequest;
use Light\Db\Database;
use Light\GraphQL\{Engine, Server};
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

final class Recorder implements EventDispatcherInterface
{
    public array $events = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;
        return $event;
    }
}

final class EventDispatcherTest extends TestCase
{
    public function testDefaultAndInjectedEngineDispatchOnceForHttpAndDirectCalls(): void
    {
        foreach ([null, new Core()] as $engine) {
            $server = new Server(engine: $engine, eventDispatcher: $log = new Recorder());
            $server->registerController(new class {
                #[Query] public function getGreeting(): string { return 'hello'; }
            });
            $request = (new ServerRequest())->withParsedBody(['query' => 'query Hi {greeting}']);
            self::assertSame(['data' => ['greeting' => 'hello']], json_decode((string)$server->handle($request)->getBody(), true));
            self::assertCount(7, $log->events);
            self::assertInstanceOf(QueryParsed::class, $log->events[1]);
            self::assertSame('Hi', $log->events[1]->operationName);
            self::assertInstanceOf(ExecutionCompleted::class, end($log->events));
            $result = $server->executeQuery('{missing}');
            self::assertInstanceOf(ExecutionFailed::class, end($log->events));
            self::assertSame($result, end($log->events)->result);
        }
    }

    public function testDatabaseEngineKeepsItsDispatcherWhenWrapped(): void
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('Requires pdo_sqlite');
        $engine = Engine::database(new Database(new \PDO('sqlite::memory:')), eventDispatcher: $log = new Recorder());
        $server = (new Server(engine: $engine))->registerController(new class {
            #[Query] public function ready(): bool { return true; }
        });
        self::assertSame(['ready' => true], $server->executeQuery('{ready}')->data);
        self::assertInstanceOf(ExecutionCompleted::class, end($log->events));
    }
}

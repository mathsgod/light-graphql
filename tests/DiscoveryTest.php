<?php

declare(strict_types=1);

namespace Tests;

use Controllers\Discovery\Clock;
use Controllers\Discovery\Optional\OptionalController;
use Laminas\Diactoros\ServerRequest;
use League\Container\Container;
use Light\GraphQL\Attribute\Autowire;
use Light\GraphQL\Server;
use PHPUnit\Framework\TestCase;

final class DiscoveryTest extends TestCase
{
    private function server(Clock $clock, string $prefix): Server
    {
        $server = new Server();
        $container = $server->getContainer();
        self::assertInstanceOf(Container::class, $container);
        $container->add(Clock::class, $clock);
        $container->add('prefix', static fn() => $prefix);
        return $server->addControllerNamespace('Controllers\\Discovery');
    }

    public function testExplicitRegistrationAndOverlappingNamespaces(): void
    {
        $server = $this->server(new Clock(), 'x');
        $container = $server->getContainer();
        self::assertTrue($container->has(OptionalController::class)); // reflection alone must not opt in
        $schema = $server->getEngine()->schema()->toSDL();
        self::assertStringNotContainsString('optIn', $schema);
        self::assertStringNotContainsString('hello', $schema);
        self::assertStringContainsString('instance: String!', $schema);
        self::assertTrue($server->executeQuery('{instance(label:"attacker")}')->hasErrors());
        $container->add(OptionalController::class);
        $server->addControllerNamespace('Controllers')->addControllerNamespace('Controllers\\Discovery\\Optional');
        self::assertSame(['optIn' => true], $server->executeQuery('mutation {optIn}')->data);
        self::assertSame(['hello' => 'world'], $server->executeQuery('{hello}')->data);
    }

    public function testLazyControllerAndCacheRebinding(): void
    {
        $server = $this->server($clock = new Clock(), 'first');
        $file = tempnam(sys_get_temp_dir(), 'light-gql');
        try {
            $server->getEngine()->compile($file);
            self::assertTrue($server->executeQuery('{privateValue}')->hasErrors());
            self::assertSame(0, $clock->created);
            self::assertSame(['instance' => 'first1', 'again' => 'first1'],
                $server->executeQuery('{instance again:instance}')->data);
            self::assertSame(['instance' => 'first2'], $server->executeQuery('{instance}')->data);
            $other = $this->server(new Clock(), 'second');
            $other->getEngine()->load($file);
            self::assertSame(['instance' => 'second1'], $other->executeQuery('{instance}')->data);
            self::assertSame(2, $clock->created);
        } finally {
            unlink($file);
        }
    }

    public function testSuppliedContainerAndCustomEngine(): void
    {
        $container = new Container();
        $container->add(Clock::class, new Clock());
        $container->add('prefix', static fn() => 'external');
        $server = (new Server(container: $container, engine: new \GraphQL\Server()))
            ->addControllerNamespace('Controllers\\Discovery');
        self::assertSame(['instance' => 'external1'], $server->executeQuery('{instance}')->data);
        self::assertFalse($container->has(\Controllers\Discovery\ExampleController::class));
        self::assertTrue($server->executeQuery('{instance(label:"spoofed")}')->hasErrors());
    }

    public function testCurrentHttpRequestIsInjected(): void
    {
        $server = $this->server(new Clock(), 'test');
        $request = (new ServerRequest())->withParsedBody(['query' => '{http}']);
        foreach (['A', 'B'] as $value) {
            $response = $server->handle($request->withHeader('X-Test', $value));
            self::assertSame(['data' => ['http' => $value]], json_decode((string) $response->getBody(), true));
        }
    }

    public function testInvalidServiceTypeFailsDuringSchemaBuild(): void
    {
        $server = (new Server())->registerController(new class {
            #[\GraphQL\Attribute\Query]
            public function invalid(#[Autowire] string $service): string { return $service; }
        });
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Autowire requires');
        $server->getEngine()->schema();
    }
}

<?php

namespace Tests;

use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Stream;
use Light\GraphQL\Server;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface;
use Controllers\TestController;

class ServerTest extends TestCase
{
    private Server $server;

    protected function setUp(): void
    {
        $this->server = new Server();
        $this->server->getEngine()->register(new TestController());
    }

    public function testEngine(): void
    {
        $this->assertInstanceOf(\GraphQL\Server::class, $this->server->getEngine());
    }

    public function testGetContainerReturnsContainerInterface(): void
    {
        $this->assertInstanceOf(ContainerInterface::class, $this->server->getContainer());
    }

    public function testGetCacheReturnsCacheInterface(): void
    {
        $this->assertInstanceOf(CacheInterface::class, $this->server->getCache());
    }

    public function testExecuteQuery(): void
    {
        $result = $this->server->executeQuery('{ hello }');
        $data = $result->toArray();

        $this->assertArrayHasKey('data', $data);
        $this->assertSame('world', $data['data']['hello']);
    }

    public function testHandleJsonRequest(): void
    {
        $stream = new Stream('php://temp', 'rw');
        $stream->write(json_encode(['query' => '{ hello }']));
        $stream->rewind();

        $request = new ServerRequest(
            [], [], '/', 'POST', $stream,
            ['Content-Type' => 'application/json']
        );

        $response = $this->server->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertSame('world', $data['data']['hello']);
    }

    public function testHandleWithPreParsedBody(): void
    {
        // Simulates a request where parsedBody is already set (e.g. after UploadMiddleware processing)
        $request = new ServerRequest(
            [], [], '/', 'POST', 'php://temp', [], [], [],
            ['query' => '{ hello }']
        );

        $response = $this->server->executeGraphQLRequest($request);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertSame('world', $data['data']['hello']);
    }

    public function testHandleReturnsErrorsForInvalidQuery(): void
    {
        $stream = new Stream('php://temp', 'rw');
        $stream->write(json_encode(['query' => '{ nonExistentField }']));
        $stream->rewind();

        $request = new ServerRequest(
            [], [], '/', 'POST', $stream,
            ['Content-Type' => 'application/json']
        );

        $response = $this->server->handle($request);
        $data = json_decode((string) $response->getBody(), true);

        $this->assertArrayHasKey('errors', $data);
    }

    public function testHandleInDebugMode(): void
    {
        $server = new Server(15, true);
        $server->getEngine()->register(new TestController());

        $stream = new Stream('php://temp', 'rw');
        $stream->write(json_encode(['query' => '{ hello }']));
        $stream->rewind();

        $request = new ServerRequest(
            [], [], '/', 'POST', $stream,
            ['Content-Type' => 'application/json']
        );

        $response = $server->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertSame('world', $data['data']['hello']);
    }

    public function testUploadAndInvalidPaths(): void
    {
        $this->server->getEngine()->register(new class {
            #[\GraphQL\Attribute\Mutation]
            public function upload(\Psr\Http\Message\UploadedFileInterface $file): string
            {
                return $file->getClientFilename();
            }
        });
        $file = new \Laminas\Diactoros\UploadedFile(new Stream('php://temp', 'rw'), 0, UPLOAD_ERR_OK, 'example.txt');
        $body = [
            'operations' => json_encode(['query' => 'mutation($f:Upload!){upload(file:$f)}', 'variables' => ['f' => null]]),
            'map' => '{"0":["variables.f"]}',
        ];
        $request = new ServerRequest([], [$file], '/', 'POST', 'php://temp', [], [], [], $body);
        $response = $this->server->handle($request);
        self::assertSame(['data' => ['upload' => 'example.txt']], json_decode((string) $response->getBody(), true));
        foreach (['query', 'variables.missing', 'variables.f.bad'] as $path) {
            $body['map'] = json_encode([[$path]]);
            $response = $this->server->handle($request->withParsedBody($body));
            self::assertArrayHasKey('errors', json_decode((string) $response->getBody(), true));
        }
    }
}

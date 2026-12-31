<?php

declare(strict_types=1);

namespace Light\GraphQL;

use GraphQL\Execution\ExecutionResult;
use GraphQL\Schema\NamingStrategy;
use GraphQL\Server as GraphQLServer;
use Laminas\Diactoros\Response\JsonResponse;
use League\Container\Container as LeagueContainer;
use League\Container\ReflectionContainer;
use Light\GraphQL\Security\{AuthenticationInterface, AuthorizationInterface};
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;

class Server implements RequestHandlerInterface
{

    protected ContainerInterface $container;
    protected CacheInterface $cache;
    private GraphQLServer $engine;
    /** @var array<class-string, true> */
    private array $registered = [];
    private AuthenticationInterface|\Closure|null $authentication = null;
    private AuthorizationInterface|\Closure|null $authorization = null;
    protected bool $debug;

    public function __construct(
        int $defaultLifetime = 15,
        bool $debug = false,
        ?ContainerInterface $container = null,
        ?GraphQLServer $engine = null,
        ?int $maxComplexity = null,
        ?NamingStrategy $namingStrategy = null,
        ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        if ($engine !== null && $maxComplexity !== null) {
            throw new \InvalidArgumentException('Configure maxComplexity on the supplied GraphQL engine.');
        }
        if ($engine !== null && $namingStrategy !== null) {
            throw new \InvalidArgumentException('Configure namingStrategy on the supplied GraphQL engine.');
        }
        $this->debug = $debug;

        if ($container) {
            $this->container = $container;
        } else {
            $leagueContainer = new LeagueContainer();
            $leagueContainer->delegate(new ReflectionContainer());
            $this->container = $leagueContainer;
        }

        $this->cache = new Psr16Cache(new FilesystemAdapter("light", $defaultLifetime));

        $this->engine = $engine ? Engine::bindings($engine) : Engine::configure(
            new GraphQLServer(
                maxComplexity: $maxComplexity ?? GraphQLServer::DEFAULT_MAX_COMPLEXITY,
                namingStrategy: $namingStrategy,
            )
        );
        if ($eventDispatcher !== null) {
            $this->engine->setEventDispatcher($eventDispatcher);
        }
        $this->engine->registerScalar(UploadedFileInterface::class, new Upload());
    }

    public function addControllerNamespace(string $namespace): self
    {
        foreach ((new ControllerDiscovery($this->container))->discover($namespace) as $class) {
            $this->registerController($class);
        }
        return $this;
    }

    /**
     * A class is resolved lazily per execution. An explicit object is shared.
     * @param class-string|object $controller
     */
    public function registerController(object|string $controller): self
    {
        $class = is_string($controller) ? $controller : $controller::class;
        if (isset($this->registered[$class])) {
            return $this;
        }
        if (is_object($controller)) {
            $this->engine->register($controller);
        } else {
            $container = $this->container;
            $this->engine->registerControllerFactory($class, static function () use ($container, $class): object {
                if ($container->has($class)) {
                    return $container->get($class);
                }
                // Autowire unregistered controllers without changing the supplied container.
                return (new LeagueContainer())->delegate($container)->delegate(new ReflectionContainer())->get($class);
            });
        }
        $this->registered[$class] = true;
        return $this;
    }

    /** @param AuthenticationInterface|(\Closure(?ServerRequestInterface): AuthenticationInterface)|null $authentication */
    public function setAuthentication(AuthenticationInterface|\Closure|null $authentication): self
    {
        $this->authentication = $authentication;
        return $this;
    }

    /** @param AuthorizationInterface|(\Closure(?ServerRequestInterface): AuthorizationInterface)|null $authorization */
    public function setAuthorization(AuthorizationInterface|\Closure|null $authorization): self
    {
        $this->authorization = $authorization;
        return $this;
    }

    public function getEngine(): GraphQLServer
    {
        return $this->engine;
    }

    public function getContainer(): ContainerInterface
    {
        return $this->container;
    }

    public function getCache(): CacheInterface
    {
        return $this->cache;
    }

    public function calculateComplexity(string $query, array $variables = [], ?string $operationName = null): int
    {
        return $this->engine->calculateComplexity($query, $variables, $operationName);
    }

    /** @param array<string, mixed> $variables */
    public function executeQuery(
        ?string $query,
        array $variables = [],
        ?string $operationName = null,
        ?ServerRequestInterface $request = null,
    ): ExecutionResult {
        $authentication = $this->authentication;
        if ($authentication instanceof \Closure) {
            $authentication = $authentication($request)
                ?? throw new \UnexpectedValueException('The authentication factory must return an authentication service.');
        }
        $authorization = $this->authorization;
        if ($authorization instanceof \Closure) {
            // Never fall back to a combined service when a separate policy factory fails.
            $authorization = $authorization($request)
                ?? throw new \UnexpectedValueException('The authorization factory must return an authorization service.');
        }
        $services = new Context($authentication, $authorization, $this->container);
        $context = $request?->withAttribute(Context::class, $services) ?? $services;
        return $this->engine->execute($query ?? '', $variables, $operationName, $context);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->executeGraphQLRequest($request);
    }

    public function executeGraphQLRequest(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $body = $request->getParsedBody() ?? json_decode($request->getBody()->getContents(), true);
            if (is_array($body) && array_key_exists('operations', $body)) {
                $body = Upload::operation($body, $request->getUploadedFiles());
            }
        } catch (\InvalidArgumentException|\JsonException) {
            $body = null;
        }
        if (!is_array($body) || !is_string($body['query'] ?? null)
            || !is_array($body['variables'] ?? []) || !is_string($body['operationName'] ?? '')) {
            return new JsonResponse(['errors' => [['message' => 'Invalid request body.']]]);
        }
        try {
            $result = $this->executeQuery($body['query'], $body['variables'] ?? [], $body['operationName'] ?? null, $request);
            return new JsonResponse($result->toArray(), 200, [], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            $message = $this->debug ? $e->getMessage() : 'An internal server error occurred.';
            return new JsonResponse(['errors' => [['message' => $message]]]);
        }
    }
}

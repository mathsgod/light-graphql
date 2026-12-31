<?php

declare(strict_types=1);

namespace Controllers\Discovery;

use GraphQL\Attribute\{Context, Query};
use Light\GraphQL\Attribute\{Autowire, Logged};
use Psr\Http\Message\ServerRequestInterface;

final class ExampleController
{
    private int $instance;

    public function __construct(private Clock $clock)
    {
        $this->instance = ++$clock->created;
    }

    #[Query]
    public function instance(
        #[Autowire] Clock $clock,
        #[Autowire('prefix')] string $label,
        #[Autowire(identifier: 'optional')] ?string $suffix = null,
    ): string {
        return $this->clock === $clock ? $label . $this->instance . $suffix : 'wrong clock';
    }

    #[Query, Logged]
    public function privateValue(): int
    {
        return $this->instance;
    }

    #[Query]
    public function http(
        #[Autowire] ServerRequestInterface $request,
        #[Context] ServerRequestInterface $context,
    ): string {
        return $request === $context ? $request->getHeaderLine('X-Test') : 'wrong context';
    }
}

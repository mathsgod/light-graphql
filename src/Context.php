<?php

declare(strict_types=1);

namespace Light\GraphQL;

use Light\GraphQL\Security\{AuthenticationInterface, AuthorizationInterface};
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Services scoped to one execution. No current user is kept in schema metadata. */
final readonly class Context
{
    public ?AuthorizationInterface $authorization;

    public function __construct(
        public ?AuthenticationInterface $authentication = null,
        ?AuthorizationInterface $authorization = null,
        public ?ContainerInterface $container = null,
    ) {
        $this->authorization = $authorization ?? ($authentication instanceof AuthorizationInterface ? $authentication : null);
    }

    public static function from(mixed $context): self
    {
        if ($context instanceof ServerRequestInterface) {
            $context = $context->getAttribute(self::class);
        }
        return $context instanceof self ? $context : new self();
    }

    public function user(): ?object
    {
        return $this->authentication?->isLogged() ? $this->authentication->getUser() : null;
    }
}

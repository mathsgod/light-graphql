<?php

declare(strict_types=1);

namespace Light\GraphQL\Security;

use GraphQL\Middleware\{FieldMiddleware, FieldRequest};
use Light\GraphQL\Context;

final readonly class AccessCheck implements FieldMiddleware
{
    public function __construct(private ?string $right, private mixed $fallback) {}

    public function process(FieldRequest $request, \Closure $next): mixed
    {
        $context = Context::from($request->context);
        if ($this->right === null) {
            return $context->authentication?->isLogged() ? $next() : Denial::respond($this->fallback, Denial::LOGIN_REQUIRED);
        }
        return $context->authorization?->isAllowed($this->right) ? $next() : Denial::respond($this->fallback, Denial::FORBIDDEN);
    }
}

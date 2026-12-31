<?php

declare(strict_types=1);

namespace Light\GraphQL\Security;

interface AuthorizationInterface
{
    public function isAllowed(string $right, mixed $subject = null): bool;
}

<?php

declare(strict_types=1);

namespace Light\GraphQL\Security;

interface AuthenticationInterface
{
    public function isLogged(): bool;

    public function getUser(): ?object;
}

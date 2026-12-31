<?php

declare(strict_types=1);

namespace Controllers\Discovery\Optional;

use GraphQL\Attribute\Mutation;
use Light\GraphQL\ExplicitController;

final class OptionalController implements ExplicitController
{
    #[Mutation]
    public function optIn(): bool
    {
        return true;
    }
}

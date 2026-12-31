<?php

namespace Controllers;

use GraphQL\Attribute\Query;

class TestController
{
    #[Query]
    public function hello(): string
    {
        return 'world';
    }
}

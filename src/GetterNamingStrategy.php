<?php

declare(strict_types=1);

namespace Light\GraphQL;

use GraphQL\Schema\NamingStrategy;
use ReflectionMethod;

final class GetterNamingStrategy implements NamingStrategy
{
    public function fieldName(ReflectionMethod $method): string
    {
        if (!preg_match('/^(?:get|is)([A-Z].*)$/D', $method->name, $match)) {
            return $method->name;
        }
        // Keep leading acronyms together, e.g. getURLValue becomes urlValue.
        $name = $match[1];
        if (preg_match('/^[A-Z]+(?=[A-Z][a-z]|[^A-Za-z]|$)/', $name, $prefix)) {
            return strtolower($prefix[0]) . substr($name, strlen($prefix[0]));
        }
        return lcfirst($name);
    }
}

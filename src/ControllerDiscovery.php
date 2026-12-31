<?php

declare(strict_types=1);

namespace Light\GraphQL;

use GraphQL\Attribute\{Mutation, Query, Subscription};
use Kcs\ClassFinder\Finder\ComposerFinder;
use League\Container\DefinitionContainerInterface;
use Psr\Container\{ContainerInterface, NotFoundExceptionInterface};

final readonly class ControllerDiscovery
{
    public function __construct(private ContainerInterface $container) {}

    /** @return list<class-string> */
    public function discover(string $namespace): array
    {
        $namespace = trim($namespace, '\\');
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(?:\\\\[a-zA-Z_][a-zA-Z0-9_]*)*$/D', $namespace)) {
            throw new \InvalidArgumentException('Expected a controller namespace');
        }
        $classes = [];
        $finder = (new ComposerFinder())->inNamespace($namespace)->skipNonInstantiable();
        foreach ($finder as $class) {
            if (!$class instanceof \ReflectionClass || !$class->isInstantiable() || !$this->enabled($class)) {
                continue;
            }
            foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getAttributes(Query::class) || $method->getAttributes(Mutation::class)
                    || $method->getAttributes(Subscription::class)) {
                    $classes[$class->name] = $class->name;
                    break;
                }
            }
        }
        sort($classes, SORT_STRING);
        return $classes;
    }

    /** @param \ReflectionClass<object> $class */
    private function enabled(\ReflectionClass $class): bool
    {
        if (!$class->implementsInterface(ExplicitController::class)
            && !in_array('Light\\Framework\\GraphQL\\ExplicitController', $class->getInterfaceNames(), true)) {
            return true;
        }
        // PSR-11 has() can include arbitrary autowirable classes. Only an explicit
        // League definition or manual registerController() opts a controller in.
        if (!$this->container instanceof DefinitionContainerInterface) {
            return false;
        }
        try {
            $this->container->extend($class->name);
            return true;
        } catch (NotFoundExceptionInterface) {
            return false;
        }
    }
}

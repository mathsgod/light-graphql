<?php

declare(strict_types=1);

namespace Light\GraphQL;

use GraphQL\Schema\{FieldConfiguration, FieldConfigurator, SchemaExtension};

/** Catch missing imports on exposed resolvers without interpreting third-party attributes. */
final class AttributeValidation extends SchemaExtension implements FieldConfigurator
{
    public function configure(FieldConfiguration $field): void
    {
        $member = $field->member;
        $this->check($member);
        if ($member instanceof \ReflectionMethod) {
            foreach ($member->getParameters() as $parameter) {
                $this->check($parameter);
            }
        }
    }

    private function check(\ReflectionMethod|\ReflectionProperty|\ReflectionParameter $member): void
    {
        foreach ($member->getAttributes() as $attribute) {
            $class = $attribute->getName();
            if (class_exists($class)) {
                continue;
            }
            $parts = explode('\\', $class);
            $short = end($parts);
            if (class_exists("Light\\GraphQL\\Attribute\\$short") || class_exists("GraphQL\\Attribute\\$short")) {
                throw new \LogicException("Unresolved attribute $class on $member->name. Check the import.");
            }
        }
    }
}

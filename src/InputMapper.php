<?php

declare(strict_types=1);

namespace Light\GraphQL;

use GraphQL\Attribute\ListOf;
use GraphQL\Schema\{SchemaExtension, TypeMapper};
use phpDocumentor\Reflection\{DocBlockFactory, DocBlockFactoryInterface, Type};
use phpDocumentor\Reflection\DocBlock\Tags\{Param, Var_};
use phpDocumentor\Reflection\Types;

/** Light's property-based inputs, @var / @param lists and JSON results. */
final class InputMapper extends SchemaExtension implements TypeMapper
{
    private ?DocBlockFactoryInterface $docs = null;
    /** @var array<class-string, Types\Context> */
    private array $contexts = [];

    /** @param \ReflectionClass<object> $class */
    public function inputName(\ReflectionClass $class): ?string
    {
        // Keep the original names of constructor-based core inputs.
        $name = $class->getShortName();
        return !$class->getConstructor() && !str_ends_with($name, 'Input') ? $name . 'Input' : null;
    }

    public function map(\ReflectionMethod|\ReflectionProperty|\ReflectionParameter $member, bool $input): string|ListOf|null
    {
        $type = $member instanceof \ReflectionMethod ? $member->getReturnType() : $member->getType();
        if ($type instanceof \ReflectionNamedType && $type->getName() === 'mixed') {
            return 'mixed';
        }
        if (!$input || $member instanceof \ReflectionMethod) {
            return null;
        }
        if ($type !== null && (!$type instanceof \ReflectionNamedType || !in_array($type->getName(), ['array', 'iterable'], true))) {
            return null;
        }
        $parameter = $member instanceof \ReflectionParameter;
        $doc = ($parameter ? $member->getDeclaringFunction() : $member)->getDocComment();
        $class = $member->getDeclaringClass();
        if (!$doc || !$class) {
            return null;
        }
        $this->docs ??= DocBlockFactory::createInstance();
        $context = $this->contexts[$class->name] ??= (new Types\ContextFactory())->createFromReflector($class);
        $tags = $this->docs->create($doc, $context)->getTagsByName($parameter ? 'param' : 'var');
        foreach ($tags as $tag) {
            if ($tag instanceof Param && $tag->getVariableName() !== $member->name) {
                continue;
            }
            if ($tag instanceof Param || $tag instanceof Var_) {
                return $this->documentedInput($tag->getType(), $type === null);
            }
        }
        return null;
    }

    private function documentedInput(?Type $type, bool $untyped): string|ListOf|null
    {
        if ($type instanceof Types\Nullable) {
            $type = $type->getActualType();
        } elseif ($type instanceof Types\Compound) {
            $types = array_filter(iterator_to_array($type), static fn(Type $part) => !$part instanceof Types\Null_);
            $type = count($types) === 1 ? reset($types) : null;
        }
        if ($untyped) {
            return $type instanceof Types\Mixed_ ? 'mixed' : null;
        }
        if (!$type instanceof Types\Array_ || ($type->getOriginalKeyType() && !$type->getOriginalKeyType() instanceof Types\Integer)) {
            return null;
        }
        $item = $type->getValueType();
        return new ListOf($item instanceof Types\Mixed_ ? MixedScalar::class : ltrim((string) $item, '\\'));
    }
}

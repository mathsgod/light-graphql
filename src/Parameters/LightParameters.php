<?php

declare(strict_types=1);

namespace Light\GraphQL\Parameters;

use GraphQL\Exception\UserError;
use GraphQL\Middleware\FieldRequest;
use GraphQL\Schema\{ParameterMapping, ParameterResolver};
use Light\Db\{Database, Model};
use Light\GraphQL\Attribute\{Autowire, InjectUser, LoadModel};
use Light\GraphQL\Context;
use Light\GraphQL\Security\{AuthenticationInterface, AuthorizationInterface, Denial};
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class LightParameters implements ParameterResolver
{
    public function __construct(private ?Database $database = null) {}

    public function map(\ReflectionParameter $parameter): ?ParameterMapping
    {
        $attributes = [
            ...$parameter->getAttributes(Autowire::class),
            ...$parameter->getAttributes(InjectUser::class),
            ...$parameter->getAttributes(LoadModel::class),
        ];
        if (!$attributes) {
            return null;
        }
        if (count($attributes) !== 1) {
            throw new \LogicException("Conflicting injections for $parameter->name");
        }
        $attribute = $attributes[0]->newInstance();
        $type = $parameter->getType();
        $class = $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
        if ($attribute instanceof LoadModel) {
            if (!$class || !is_subclass_of($class, Model::class) || $parameter->allowsNull() || $parameter->isOptional()) {
                throw new \LogicException('LoadModel requires a required, non-nullable Light model parameter.');
            }
            return new ParameterMapping('Int!', $attribute->id, ['model' => $class]);
        }
        if ($attribute instanceof InjectUser) {
            // Reject anonymous calls before looking up records, even if LoadModel comes first.
            return new ParameterMapping(options: ['user' => true, 'nullable' => $parameter->allowsNull()], priority: 1);
        }
        $id = $attribute->identifier ?? $class;
        if ($id === null || $id === '') {
            throw new \LogicException("Autowire requires a class type or service identifier for $parameter->name");
        }
        $options = ['service' => $id];
        if ($parameter->isDefaultValueAvailable()) {
            $options['default'] = $parameter->getDefaultValue();
        }
        return new ParameterMapping(options: $options);
    }

    /** @param array<string, mixed> $options */
    public function resolve(mixed $value, FieldRequest $request, array $options): mixed
    {
        if (isset($options['model'])) {
            $class = $options['model'];
            $model = $this->database ? $class::on($this->database)->get($value) : $class::Get($value);
            return $model ?? throw new UserError('Record not found.');
        }
        $context = Context::from($request->context);
        if (isset($options['user'])) {
            $user = $context->user();
            if ($user === null && !$options['nullable']) {
                throw new UserError(Denial::LOGIN_REQUIRED);
            }
            return $user;
        }
        $id = $options['service'];
        $service = match ($id) {
            ServerRequestInterface::class => $request->context instanceof ServerRequestInterface ? $request->context : null,
            ContainerInterface::class => $context->container,
            Context::class => $context,
            AuthenticationInterface::class => $context->authentication,
            AuthorizationInterface::class => $context->authorization,
            default => match (true) {
                $context->authentication instanceof $id => $context->authentication,
                $context->authorization instanceof $id => $context->authorization,
                $context->container?->has($id) => $context->container->get($id),
                default => null,
            },
        };
        if ($service === null && array_key_exists('default', $options)) {
            return $options['default'];
        }
        return $service ?? throw new \LogicException("Missing service $id");
    }
}

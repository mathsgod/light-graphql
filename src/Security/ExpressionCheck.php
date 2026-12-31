<?php

declare(strict_types=1);

namespace Light\GraphQL\Security;

use GraphQL\Middleware\{Invocation, InvocationMiddleware};
use Light\GraphQL\Context;
use Symfony\Component\ExpressionLanguage\{ExpressionLanguage, SyntaxError};

final readonly class ExpressionCheck implements InvocationMiddleware
{
    public function __construct(private string $expression, private mixed $fallback, private string $message) {}

    public static function validate(string $expression, \ReflectionMethod|\ReflectionProperty $member): void
    {
        $names = ['user', 'this', 'authenticationService', 'authorizationService'];
        if ($member instanceof \ReflectionMethod) {
            foreach ($member->getParameters() as $parameter) {
                $names[] = $parameter->name;
            }
        }
        try {
            self::language()->lint($expression, $names);
        } catch (SyntaxError $error) {
            throw new \LogicException("Invalid Security expression on $member->class::$member->name", 0, $error);
        }
    }

    public function invoke(Invocation $invocation, \Closure $next): mixed
    {
        $context = Context::from($invocation->request->context);
        $variables = [
            'user' => $context->user(),
            'this' => $invocation->target,
            'authenticationService' => $context->authentication,
            'authorizationService' => $context->authorization,
        ] + $invocation->parameters;
        $allowed = self::language()->evaluate($this->expression, $variables);
        if (!is_bool($allowed)) {
            throw new \UnexpectedValueException('Security expressions must return a boolean.');
        }
        return $allowed ? $next() : Denial::respond($this->fallback, $this->message);
    }

    /** Cache parsed attribute expressions only. All identity and service values are invocation-local. */
    private static function language(): ExpressionLanguage
    {
        static $language;
        if (!$language) {
            $language = new ExpressionLanguage();
            $noCompile = static fn() => throw new \LogicException('Security expressions are interpreted.');
            $language->register('is_granted', $noCompile, static fn(array $vars, string $right, mixed $subject = null): bool =>
                $vars['authorizationService']?->isAllowed($right, $subject) ?? false);
            $language->register('is_logged', $noCompile, static fn(array $vars): bool =>
                $vars['authenticationService']?->isLogged() ?? false);
        }
        return $language;
    }
}

<?php

declare(strict_types=1);

namespace Light\GraphQL\Security;

use GraphQL\Exception\UserError;
use GraphQL\Schema\FieldConfiguration;
use Light\GraphQL\Attribute\FailWith;

/** An omitted fallback raises an error. Explicit false and null are both valid results. */
enum Denial
{
    case Raise;

    public const LOGIN_REQUIRED = 'You need to be logged to access this field';
    public const FORBIDDEN = 'You do not have sufficient rights to access this field';

    public static function fallback(FieldConfiguration $field, mixed $override = self::Raise): mixed
    {
        $attribute = $field->member->getAttributes(FailWith::class)[0] ?? null;
        if ($override === self::Raise && $attribute) {
            $override = $attribute->newInstance()->value;
        }
        if ($override === null) {
            $field->nullable();
        }
        return $override;
    }

    public static function respond(mixed $fallback, string $message): mixed
    {
        return $fallback === self::Raise ? throw new UserError($message) : $fallback;
    }
}

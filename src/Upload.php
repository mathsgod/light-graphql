<?php

declare(strict_types=1);

namespace Light\GraphQL;

use GraphQL\Schema\Scalar;
use GraphQL\Attribute\ScalarType;
use Psr\Http\Message\UploadedFileInterface;

#[ScalarType('Upload')]
final class Upload implements Scalar
{
    public function parseValue(mixed $value): UploadedFileInterface
    {
        if (!$value instanceof UploadedFileInterface || $value->getError() !== UPLOAD_ERR_OK) {
            throw new \InvalidArgumentException('Invalid upload');
        }
        return $value;
    }

    public function serialize(mixed $value): never
    {
        throw new \LogicException('Upload is input only');
    }

    /** Map PSR-7 files into existing null placeholders in a single GraphQL operation. */
    public static function operation(array $body, array $files): array
    {
        if (!is_string($body['operations'] ?? null) || !is_string($body['map'] ?? null)) {
            throw new \InvalidArgumentException();
        }
        $operation = json_decode($body['operations'], true, 64, JSON_THROW_ON_ERROR);
        $map = json_decode($body['map'], true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($operation) || !is_array($map) || !is_array($operation['variables'] ?? null)) {
            throw new \InvalidArgumentException();
        }
        foreach ($map as $id => $paths) {
            $file = $files[$id] ?? null;
            if (!$file instanceof UploadedFileInterface || !is_array($paths) || !array_is_list($paths)) {
                throw new \InvalidArgumentException();
            }
            foreach ($paths as $path) {
                if (!is_string($path) || !str_starts_with($path, 'variables.')) {
                    throw new \InvalidArgumentException();
                }
                $slot = &$operation;
                foreach (explode('.', $path) as $key) {
                    if ($key === '' || !is_array($slot) || !array_key_exists($key, $slot)) {
                        throw new \InvalidArgumentException();
                    }
                    $slot = &$slot[$key];
                }
                if ($slot !== null) {
                    throw new \InvalidArgumentException();
                }
                $slot = $file;
                unset($slot);
            }
        }
        return $operation;
    }
}

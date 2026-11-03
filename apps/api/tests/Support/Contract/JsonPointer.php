<?php

namespace Tests\Support\Contract;

use PHPUnit\Framework\Assert;
use stdClass;

/** JSON Pointer jako fragment URI podle RFC 6901 a RFC 3986. */
final class JsonPointer
{
    public static function resolve(stdClass $document, string $ref): mixed
    {
        return self::find($document, self::segments($ref));
    }

    /** @param list<string> $segments */
    public static function find(stdClass $document, array $segments): mixed
    {
        $node = $document;
        foreach ($segments as $segment) {
            if ($node instanceof stdClass && property_exists($node, $segment)) {
                $node = $node->{$segment};
            } elseif (is_array($node) && ctype_digit($segment) && array_key_exists((int) $segment, $node)) {
                $node = $node[(int) $segment];
            } else {
                Assert::fail('Kontrakt nemá '.self::encode($segments).'.');
            }
        }

        return $node;
    }

    /** @return list<string> */
    public static function segments(string $ref): array
    {
        Assert::assertStringStartsWith('#/', $ref, "Kontrakt odkazuje mimo sebe: {$ref}.");

        return array_map(
            fn (string $part) => str_replace(['~1', '~0'], ['/', '~'], rawurldecode($part)),
            explode('/', substr($ref, 2)),
        );
    }

    /** @param list<string> $segments */
    public static function encode(array $segments): string
    {
        return '#/'.implode('/', array_map(
            fn (string $part) => rawurlencode(str_replace(['~', '/'], ['~0', '~1'], $part)),
            $segments,
        ));
    }
}

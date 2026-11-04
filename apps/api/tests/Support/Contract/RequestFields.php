<?php

namespace Tests\Support\Contract;

use PHPUnit\Framework\Assert;
use stdClass;
use Tests\Support\Contracts;

/**
 * Pole, která API přijímá, podle commitnutého kontraktu: vlastnosti těl požadavků a parametry
 * dotazu, vnořené tečkou a položky seznamu jako `*` (`consents.*.name`), tedy v tvaru, v jakém
 * je validace hledá v `validation.attributes`. Odkazy řeší {@see JsonPointer}, skládání schémat
 * (`allOf`, `anyOf`, `oneOf`) prochází stejně jako {@see StrictSchema}.
 */
final class RequestFields
{
    /** @return list<string> */
    public static function all(): array
    {
        $document = json_decode(Contracts::read('openapi.json'), flags: JSON_THROW_ON_ERROR);
        Assert::assertInstanceOf(stdClass::class, $document);
        $fields = [];
        foreach (self::entries(self::field($document, 'paths')) as $operations) {
            foreach (self::entries($operations) as $operation) {
                foreach (self::entries(self::field($operation, 'parameters')) as $parameter) {
                    $parameter = self::resolve($document, $parameter);
                    $name = self::field($parameter, 'name');
                    if (self::field($parameter, 'in') === 'query' && is_string($name)) {
                        $fields[] = $name;
                    }
                }
                $content = self::field(self::field($operation, 'requestBody'), 'content');
                $body = self::field(self::field($content, 'application/json'), 'schema');
                array_push($fields, ...self::nested($document, $body, '', []));
            }
        }

        $fields = array_values(array_unique($fields));
        sort($fields);

        return $fields;
    }

    /**
     * @param  list<string>  $stack  odkazy na cestě sem, aby rekurzivní schéma neskončilo smyčkou
     * @return list<string>
     */
    private static function nested(stdClass $document, mixed $schema, string $prefix, array $stack): array
    {
        $ref = self::field($schema, '$ref');
        if (is_string($ref)) {
            if (in_array($ref, $stack, true)) {
                return [];
            }
            $stack[] = $ref;
        }
        $schema = self::resolve($document, $schema);
        $fields = [];
        foreach (self::entries(self::field($schema, 'properties')) as $name => $property) {
            $fields[] = $prefix.$name;
            array_push($fields, ...self::nested($document, $property, "{$prefix}{$name}.", $stack));
        }
        $items = self::field($schema, 'items');
        if ($prefix !== '' && $items instanceof stdClass) {
            $fields[] = $prefix.'*';
            array_push($fields, ...self::nested($document, $items, "{$prefix}*.", $stack));
        }
        foreach (StrictSchema::IN_PLACE as $composition) {
            foreach (self::entries(self::field($schema, $composition)) as $part) {
                array_push($fields, ...self::nested($document, $part, $prefix, $stack));
            }
        }

        return $fields;
    }

    private static function resolve(stdClass $document, mixed $node): mixed
    {
        while (is_string($ref = self::field($node, '$ref'))) {
            $node = JsonPointer::resolve($document, $ref);
        }

        return $node;
    }

    private static function field(mixed $node, string $key): mixed
    {
        return $node instanceof stdClass ? ($node->{$key} ?? null) : null;
    }

    /** @return array<mixed> */
    private static function entries(mixed $node): array
    {
        return is_array($node) || $node instanceof stdClass ? (array) $node : [];
    }
}

<?php

namespace Tests\Support\Contract;

use PHPUnit\Framework\Assert;
use Tests\Support\Contracts;

/**
 * Pole, která API přijímá, podle commitnutého kontraktu: vlastnosti těl požadavků a parametry
 * dotazu, vnořené tečkou a položky seznamu jako `*` (`consents.*.name`), tedy v tvaru, v jakém
 * je validace hledá v `validation.attributes`.
 *
 * @phpstan-type Document array{
 *     paths: array<string, array<string, array{
 *         parameters?: list<array{in: string, name: string}>,
 *         requestBody?: array{content: array<string, array{schema: array<string, mixed>}>},
 *     }>>,
 *     components: array{schemas: array<string, array<string, mixed>>},
 * }
 */
final class RequestFields
{
    private const string SCHEMAS = '#/components/schemas/';

    /** @return list<string> */
    public static function all(): array
    {
        /** @var Document $document */
        $document = json_decode(Contracts::read('openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        $fields = [];
        foreach ($document['paths'] as $operations) {
            foreach ($operations as $operation) {
                foreach ($operation['parameters'] ?? [] as $parameter) {
                    if ($parameter['in'] === 'query') {
                        $fields[] = $parameter['name'];
                    }
                }
                $body = $operation['requestBody']['content']['application/json']['schema'] ?? null;
                if ($body !== null) {
                    array_push($fields, ...self::nested($document, $body, ''));
                }
            }
        }

        $fields = array_values(array_unique($fields));
        sort($fields);

        return $fields;
    }

    /**
     * @param  Document  $document
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private static function nested(array $document, array $schema, string $prefix): array
    {
        $schema = self::resolve($document, $schema);
        $fields = [];
        /** @var array<string, array<string, mixed>> $properties */
        $properties = $schema['properties'] ?? [];
        foreach ($properties as $name => $property) {
            $fields[] = $prefix.$name;
            array_push($fields, ...self::nested($document, $property, "{$prefix}{$name}."));
        }
        if ($prefix !== '' && is_array($schema['items'] ?? null)) {
            /** @var array<string, mixed> $items */
            $items = $schema['items'];
            $fields[] = $prefix.'*';
            array_push($fields, ...self::nested($document, $items, "{$prefix}*."));
        }

        return $fields;
    }

    /**
     * @param  Document  $document
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function resolve(array $document, array $schema): array
    {
        while (is_string($ref = $schema['$ref'] ?? null)) {
            Assert::assertStringStartsWith(self::SCHEMAS, $ref, "Kontrakt odkazuje mimo schémata: {$ref}.");
            $schema = $document['components']['schemas'][substr($ref, strlen(self::SCHEMAS))];
        }

        return $schema;
    }
}

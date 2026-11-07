<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Ai\Schemas\StrictSchema;

/**
 * Stavební kameny JSON Schema obsahu návrhu ({@see ProposalType::payloadSchema()},
 * {@see Question\QuestionContent::payloadSchema()}): moduly z nich skládají tvar svého obsahu,
 * kontrakt API ho převezme beze změny.
 */
final class PayloadSchema
{
    public const array TEXT = ['type' => 'string'];

    public const array ID = ['type' => 'string', 'format' => 'uuid'];

    public const array COUNT = ['type' => 'integer', 'minimum' => 0];

    /**
     * Řetězec z výčtu (diskriminátor `kind`, stav).
     *
     * @return array{type: 'string', enum: list<string>}
     */
    public static function names(string ...$names): array
    {
        return ['type' => 'string', 'enum' => array_values($names)];
    }

    /**
     * Uzavřený objekt: pole `$required` povinná, `$optional` nepovinná, nic navíc.
     *
     * @param  array<string, mixed>  $required
     * @param  array<string, mixed>  $optional
     * @return array<string, mixed>
     */
    public static function object(array $required, array $optional = []): array
    {
        return [...self::shape($required, $optional), 'additionalProperties' => false];
    }

    /**
     * Objekt bez uzavření, jako větev `allOf`.
     *
     * @param  array<string, mixed>  $required
     * @param  array<string, mixed>  $optional
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>}
     */
    public static function shape(array $required, array $optional = []): array
    {
        return ['type' => 'object', 'properties' => [...$required, ...$optional], 'required' => array_keys($required)];
    }

    /**
     * @param  array<string, mixed>  $items
     * @return array{type: 'array', items: array<string, mixed>}
     */
    public static function listOf(array $items): array
    {
        return ['type' => 'array', 'items' => $items];
    }

    /** @param  array<string, mixed>  $schema */
    public static function json(array $schema): string
    {
        return json_encode($schema, StrictSchema::JSON_FLAGS);
    }
}

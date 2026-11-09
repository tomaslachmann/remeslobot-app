<?php

namespace App\Domain\Drawer\Records;

use App\Support\Registry\Named;
use InvalidArgumentException;

/**
 * Pole, podle kterých smí výpis druhu záznamu filtrovat: jméno pole a jeho JSON Schema. Z něj se
 * skládá schéma `list_records` (#843) a proti němu se ověřuje {@see RecordQuery}.
 */
final readonly class FilterSchema
{
    /**
     * @param  array<string, array<string, mixed>>  $properties  jméno pole => JSON Schema hodnoty ({@see reference()}, {@see oneOf()}, {@see date()})
     */
    public function __construct(public array $properties = [])
    {
        foreach (array_keys($properties) as $field) {
            if (preg_match('/'.Named::PATTERN.'/', $field) !== 1) {
                throw new InvalidArgumentException("Pole filtru „{$field}“ je mimo tvar ".Named::PATTERN.'.');
            }
        }
    }

    /**
     * Odkaz na jiný záznam (člověk, zakázka) jeho UUID.
     *
     * @return array<string, mixed>
     */
    public static function reference(string $description): array
    {
        return ['type' => 'string', 'format' => 'uuid', 'description' => $description];
    }

    /**
     * Jedna z hodnot (stav druhu, role).
     *
     * @param  non-empty-list<string>  $values
     * @return array<string, mixed>
     */
    public static function oneOf(array $values, string $description): array
    {
        return ['type' => 'string', 'enum' => $values, 'description' => $description];
    }

    /**
     * Den (`2026-11-09`); období jsou dvě taková pole, od a do.
     *
     * @return array<string, mixed>
     */
    public static function date(string $description): array
    {
        return ['type' => 'string', 'format' => 'date', 'description' => $description];
    }

    /**
     * @return list<string>
     */
    public function fields(): array
    {
        return array_keys($this->properties);
    }

    /** JSON Schema objektu filtrů: jen pole druhu, každé nepovinné. */
    public function toJson(): string
    {
        return json_encode(
            ['type' => 'object', 'properties' => (object) $this->properties, 'additionalProperties' => false],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        );
    }
}

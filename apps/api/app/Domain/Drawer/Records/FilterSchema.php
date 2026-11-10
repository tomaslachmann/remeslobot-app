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
    /** Odkaz na člověka: stejně pojmenovaný u každého druhu, aby šlo hledat napříč druhy u jednoho člověka. */
    public const string PERSON = 'person_id';

    /** Odkaz na zakázku, stejně pojmenovaný u každého druhu. */
    public const string JOB = 'job_id';

    public const string FROM = 'from';

    public const string TO = 'to';

    /**
     * @param  array<string, array<string, mixed>>  $properties  jméno pole => JSON Schema hodnoty ({@see reference()}, {@see oneOf()}, {@see date()}, {@see period()})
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
     * Den (`2026-11-09`).
     *
     * @return array<string, mixed>
     */
    public static function date(string $description): array
    {
        return ['type' => 'string', 'format' => 'date', 'description' => $description];
    }

    /**
     * Období jako pole {@see FROM} a {@see TO}, stejně pojmenovaná u každého druhu, aby šlo
     * hledat napříč druhy v jednom období; rozbalí se do polí schématu (`...FilterSchema::period()`).
     *
     * @param  string  $what  čeho je to období („Vznik zakázky“)
     * @return array<string, array<string, mixed>>
     */
    public static function period(string $what): array
    {
        return [
            self::FROM => self::date("{$what}: od tohoto dne včetně."),
            self::TO => self::date("{$what}: do tohoto dne včetně."),
        ];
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

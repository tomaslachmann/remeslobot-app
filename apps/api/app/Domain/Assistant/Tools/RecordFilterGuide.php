<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\RecordKinds;

/**
 * Co čtecí nástroje šuplíku (#843) řeknou modelu o druzích záznamů a jejich filtrech: kde se dá
 * číst a co které pole u kterého druhu znamená. Skládá se při startu z registru ({@see RecordKinds},
 * {@see FilterSchema}), takže nový druh se do popisů dostane registrací a `list_records`
 * i `search_records` o něm říkají totéž.
 */
final readonly class RecordFilterGuide
{
    /** Kde Bára vezme ID pro filtr, který odkazuje na jiný záznam ({@see FilterSchema::reference()}). */
    public const string REFERENCES = 'ID člověka nebo zakázky pro filtr vezmi z adresy jejich záznamu (druh/id): je to část za lomítkem.';

    /**
     * @param  array<string, array{section: string, fields: list<string>}>  $kinds  druh => přihrádka a pole filtrů
     * @param  array<string, array<string, mixed>>  $properties  pole => JSON Schema s významem u každého druhu
     */
    private function __construct(private array $kinds, private array $properties) {}

    public static function of(RecordKinds $kinds): self
    {
        $places = [];
        $schemas = [];
        $meanings = [];

        foreach ($kinds->all() as $kind) {
            $filters = $kind->filters();
            $places[$kind->name()] = ['section' => $kind->section(), 'fields' => $filters->fields()];

            foreach ($filters->properties as $field => $schema) {
                $meaning = $schema['description'] ?? null;
                unset($schema['description']);
                $schemas[$field][] = $schema;
                $meanings[$field][] = $kind->name().(is_string($meaning) ? ": {$meaning}" : '');
            }
        }

        $properties = [];
        foreach ($schemas as $field => $variants) {
            // Stejně pojmenované pole může mít u dvou druhů jiný tvar: pak schéma nástroje tvar
            // neříká a ověří ho až dotaz druhu.
            $shape = count(array_unique(array_map(fn ($variant) => json_encode($variant, JSON_THROW_ON_ERROR), $variants))) === 1 ? $variants[0] : [];
            $properties[$field] = [...$shape, 'description' => implode(' ', $meanings[$field])];
        }

        return new self($places, $properties);
    }

    /**
     * Druhy s přihrádkou a poli, kterými je jde filtrovat: „jobs (přihrádka jobs): person_id, from“.
     *
     * @param  list<string>|null  $only  jen tahle pole (nástroj jiná nebere); `null` = všechna
     */
    public function places(?array $only = null): string
    {
        $places = [];

        foreach ($this->kinds as $name => $kind) {
            $fields = $only === null ? $kind['fields'] : array_values(array_intersect($kind['fields'], $only));
            $places[] = "{$name} (přihrádka {$kind['section']}): ".($fields === [] ? 'bez filtrů' : implode(', ', $fields));
        }

        return implode('; ', $places);
    }

    /**
     * Pole filtrů pro schéma nástroje; popis každého říká, co pole znamená u kterého druhu.
     *
     * @param  list<string>|null  $only  jen tahle pole; `null` = všechna
     * @return array<string, array<string, mixed>>
     */
    public function properties(?array $only = null): array
    {
        return $only === null ? $this->properties : array_intersect_key($this->properties, array_flip($only));
    }
}

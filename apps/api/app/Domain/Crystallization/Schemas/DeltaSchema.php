<?php

namespace App\Domain\Crystallization\Schemas;

use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Crystallization\Output\DeltaReader;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Values\ValueKinds;
use Illuminate\Support\Str;

/**
 * Strict schéma `<Druh>Delta` druhu věty pro další okna diktátu (návrh §3.2): jen změny slotů,
 * nikdy celý blok. Tvar je pro všechny druhy stejný, druh dodá své sloty a druhy hodnot, které
 * sloty berou:
 *
 * - `sentence_kind`: jeden z registrovaných druhů; jiný než dosud přepne schéma od dalšího okna,
 * - `changes`: `{slot, value}`, hodnota nebo smazání (druh hodnoty, který bere každý slot),
 * - `new_rows`: `{tmp_id, values: [{field, value}]}` (jen druh s řádky); `row_id` přidělí kód,
 * - `corrections`: `{slots, segment_id, from, to}`, rozsah znaků ve finálním segmentu,
 * - `questions`: `{slot, question, options}`,
 * - `remainder`: co z okna do slotů nepatří.
 *
 * Hodnota je jediná definice v `$defs`, takže schéma má jeden union parametr a žádný volitelný
 * (rozpočet hlídá test). Převod výstupu dělá {@see DeltaReader}.
 */
final readonly class DeltaSchema
{
    public function __construct(private SentenceKinds $kinds, private ValueKinds $values) {}

    public function for(SentenceKind $kind): OutputSchema
    {
        $slots = $kind->slots();
        $slot = JsonShapes::text($this->slotDescription($slots));
        $newRows = ! $slots->holdsRows() ? [] : ['new_rows' => JsonShapes::listOf([
            'tmp_id' => JsonShapes::text('tvoje id nového řádku, platí jen v tomto okně'),
            'values' => JsonShapes::listOf(['field' => JsonShapes::oneOf(array_keys($slots->rowFields)), 'value' => JsonShapes::VALUE]),
        ])];

        return JsonShapes::output(Str::studly($kind->name()).'Delta', [
            ...StrictSchema::object([
                'sentence_kind' => JsonShapes::oneOf($this->kinds->names()),
                'changes' => JsonShapes::listOf(['slot' => $slot, 'value' => JsonShapes::VALUE]),
                ...$newRows,
                'corrections' => JsonShapes::listOf([
                    'slots' => ['type' => 'array', 'items' => $slot],
                    'segment_id' => JsonShapes::text(),
                    'from' => ['type' => 'integer', 'description' => 'první znak opravy v textu segmentu, od 0'],
                    'to' => ['type' => 'integer', 'description' => 'znak za koncem opravy'],
                ]),
                'questions' => JsonShapes::listOf([
                    'slot' => $slot,
                    'question' => JsonShapes::text(),
                    'options' => ['type' => 'array', 'items' => JsonShapes::VALUE],
                ]),
                'remainder' => JsonShapes::text(),
            ]),
            '$defs' => ['value' => $this->values->union($slots->valueKinds())],
        ]);
    }

    /** Které klíče slotů druh věty má a jaké druhy hodnot berou, pro popis pole `slot`. */
    private function slotDescription(SentenceSlots $slots): string
    {
        $description = 'klíč slotu (druhy hodnot, které bere; '.implode(', ', $this->values->everySlot()).' bere každý): '.self::listed($slots->fields);

        if (! $slots->holdsRows()) {
            return $description;
        }

        $field = '<pole>';

        return $description.'; slot v řádku '.RowSlot::key('<row_id>', $field)
            .', slot nového řádku z tohoto okna '.RowSlot::newRowKey('<tmp_id>', $field)
            .', pole řádku: '.self::listed($slots->rowFields);
    }

    /** @param  array<string, list<string>>  $fields */
    private static function listed(array $fields): string
    {
        return implode(', ', array_map(fn (string $field, array $kinds) => $field.' ('.implode('|', $kinds).')', array_keys($fields), $fields));
    }
}

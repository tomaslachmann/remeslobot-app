<?php

namespace App\Domain\Crystallization\Schemas;

use App\Domain\Ai\OutputSchema;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Output\OutputFields;
use App\Domain\Crystallization\Output\WindowOutput;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Values\ValueKinds;

/**
 * Malé schéma prvního okna diktátu (návrh §3.2): `{sentence_kind, who}` nad registrovanými
 * druhy vět. Model jím jen řekne, co řemeslník diktuje a komu; od dalšího okna dostane schéma
 * `<Druh>Delta` toho druhu. Router nabízí jen registrované druhy.
 */
final readonly class Router
{
    public const string NAME = 'Router';

    /** Druh hodnoty společného slotu `who`. */
    private const string WHO_VALUE = 'person';

    public function __construct(private SentenceKinds $kinds, private ValueKinds $values) {}

    public function schema(): OutputSchema
    {
        return JsonShapes::output(self::NAME, JsonShapes::object([
            'sentence_kind' => JsonShapes::oneOf($this->kinds->names()),
            SentenceSlots::WHO => ['anyOf' => [$this->values->schema(self::WHO_VALUE), ['type' => 'null']]],
        ]));
    }

    /** @param  array<string, mixed>  $output */
    public function read(array $output): WindowOutput
    {
        $who = OutputFields::nullableObject($output, SentenceSlots::WHO);
        $changes = $who === null ? [] : [SlotChange::of(SentenceSlots::WHO, $this->values->read($who))];

        return new WindowOutput(new Delta(OutputFields::string($output, 'sentence_kind'), $changes));
    }
}

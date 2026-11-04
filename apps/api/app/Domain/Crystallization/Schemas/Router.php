<?php

namespace App\Domain\Crystallization\Schemas;

use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;
use App\Domain\Crystallization\Output\OutputFields;
use App\Domain\Crystallization\Output\WindowOutput;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Values\ValueKinds;

/**
 * Malé schéma prvního okna diktátu (návrh §3.2): `{sentence_kind, who}` nad registrovanými
 * druhy vět. Model jím jen řekne, co řemeslník diktuje a komu (člověk z kontextu, nový člověk,
 * nebo zatím nic); od dalšího okna dostane schéma `<Druh>Delta` toho druhu. Router nabízí jen
 * registrované druhy.
 */
final readonly class Router
{
    public const string NAME = 'Router';

    public function __construct(private SentenceKinds $kinds, private ValueKinds $values) {}

    public function schema(): OutputSchema
    {
        $who = array_map($this->values->schema(...), $this->whoKinds());

        return JsonShapes::output(self::NAME, StrictSchema::object([
            'sentence_kind' => JsonShapes::oneOf($this->kinds->names()),
            SentenceSlots::WHO => ['anyOf' => [...$who, ['type' => 'null']]],
        ]));
    }

    /** @param  array<string, mixed>  $output */
    public function read(array $output): WindowOutput
    {
        $who = OutputFields::nullableObject($output, SentenceSlots::WHO);
        $valid = $who !== null && $this->values->valid($who);
        $changes = $valid ? [SlotChange::of(SentenceSlots::WHO, $this->values->read($who))] : [];
        $discarded = $who !== null && ! $valid ? [new DiscardedEntry(SentenceSlots::WHO, DiscardReason::InvalidValue)] : [];

        return new WindowOutput(new Delta(OutputFields::string($output, 'sentence_kind'), $changes), $discarded);
    }

    /**
     * Druhy hodnot slotu `who` ze stejné definice jako v druzích vět: co bere `who` aspoň
     * jednoho registrovaného druhu. Druh, který `who` nemá, ho ze vstupu zahodí sám.
     *
     * @return list<string>
     */
    private function whoKinds(): array
    {
        $kinds = array_map(fn (SentenceKind $kind) => $kind->slots()->fields[SentenceSlots::WHO] ?? [], $this->kinds->all());

        return array_values(array_unique(array_merge(...$kinds)));
    }
}

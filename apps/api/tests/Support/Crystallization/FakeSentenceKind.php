<?php

namespace Tests\Support\Crystallization;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rules\SlotRules;
use App\Domain\Crystallization\Rules\ValueRule;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\BlockWrite;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Sentences\WritesBeforeProposals;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Text\TextValue;

/**
 * Modul druhu věty pro testy jádra. Bez vlastních pravidel udělá jediné pravidlo z hodnoty
 * {@see self::IMPLAUSIBLE} nejasný slot; s pravidly (`$rules`) skládá jen ta. Výchozí sloty
 * jsou ty, které používají testy stabilizátoru, a berou text ({@see DictationRun::value()}),
 * pokud test nedá jiné druhy hodnot; jiné jméno a sloty slouží testům přepnutí druhu věty.
 */
final class FakeSentenceKind implements SentenceKind, WritesBeforeProposals
{
    public const string NAME = 'fake';

    public const string IMPLAUSIBLE = 'nevěrohodná';

    /** @var list<string> sloty, na které stabilizátor pravidla zavolal */
    public array $checked = [];

    /** @var list<ValueContext> kontext každého volání pravidel */
    public array $contexts = [];

    /** @var list<BlockWrite> zápisy před návrhy, které hotový blok vrátí; výchozí žádné */
    public array $writes = [];

    /**
     * @param  list<string>  $fields
     * @param  list<string>  $rowFields
     * @param  array<string, list<ValueRule>>|null  $rules  pravidla podle pole místo výchozího
     * @param  list<string>  $valueKinds  druhy hodnot, které berou všechny sloty
     * @param  int  $proposals  kolik návrhů z hotového bloku složí (klíče `block`, `block2`…)
     */
    public function __construct(
        private string $name = self::NAME,
        private array $fields = ['who', 'quantity', 'price'],
        private array $rowFields = ['quantity', 'item'],
        private ?array $rules = null,
        private array $valueKinds = [TextValue::NAME],
        private int $proposals = 1,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function blockQuestions(Block $block): array
    {
        return [];
    }

    public function slots(): SentenceSlots
    {
        $accepting = fn (array $fields) => array_fill_keys($fields, $this->valueKinds);

        $named = array_unique([...$this->fields, ...$this->rowFields]);

        return new SentenceSlots($accepting($this->fields), $accepting($this->rowFields), array_combine($named, $named));
    }

    public function questionFor(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        $this->checked[] = $slot;
        $this->contexts[] = $context;

        if ($this->rules !== null) {
            return (new SlotRules($this->rules))->questionFor($slot, $value, $context);
        }

        return $value->data === DictationRun::value(self::IMPLAUSIBLE)->data
            ? new SlotQuestion($slot, 'Pravidlo: hodnota není věrohodná.')
            : null;
    }

    /** Hotový blok jako testovací příkazy ({@see FakeBlockCommand}) s hodnotami slotů mimo řádky. */
    public function proposals(Block $block): array
    {
        return array_map(fn (int $i) => new BlockProposal($i === 1 ? 'block' : "block{$i}", FakeBlockCommand::NAME, $block->values($this->fields)), range(1, $this->proposals));
    }

    public function writes(Block $block): array
    {
        return $this->writes;
    }
}

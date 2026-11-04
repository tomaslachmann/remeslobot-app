<?php

namespace Tests\Support\Crystallization;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Clear\ClearValue;

/**
 * Modul druhu věty pro testy jádra: jediné pravidlo nad hodnotou udělá z hodnoty
 * {@see self::IMPLAUSIBLE} nejasný slot. Výchozí sloty jsou ty, které používají testy
 * stabilizátoru; jiné jméno a sloty slouží testům přepnutí druhu věty.
 */
final class FakeSentenceKind implements SentenceKind
{
    public const string NAME = 'fake';

    public const string IMPLAUSIBLE = 'nevěrohodná';

    /** @var list<string> sloty, na které stabilizátor pravidla zavolal */
    public array $checked = [];

    /** @var list<ValueContext> kontext každého volání pravidel */
    public array $contexts = [];

    /**
     * @param  list<string>  $fields
     * @param  list<string>  $rowFields
     */
    public function __construct(
        private string $name = self::NAME,
        private array $fields = ['kdo', 'mnozstvi', 'cena'],
        private array $rowFields = ['mnozstvi', 'polozka'],
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function slots(): SentenceSlots
    {
        return new SentenceSlots($this->fields, $this->rowFields);
    }

    public function valueKinds(): array
    {
        return [ClearValue::NAME];
    }

    public function questionFor(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        $this->checked[] = $slot;
        $this->contexts[] = $context;

        return $value->data === DictationRun::value(self::IMPLAUSIBLE)->data
            ? new SlotQuestion($slot, 'Pravidlo: hodnota není věrohodná.')
            : null;
    }

    public function proposal(Block $block): BlockProposal
    {
        return new BlockProposal($this->name, $block->values($this->fields));
    }
}

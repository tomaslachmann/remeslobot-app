<?php

namespace App\Domain\Crystallization\Sentences\Appointment;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rules\SlotRules;
use App\Domain\Crystallization\Rules\Time\NightTimeRule;
use App\Domain\Crystallization\Rules\Time\PastTimeRule;
use App\Domain\Crystallization\Rules\Time\UnreadableTimeRule;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Clear\ClearValue;
use App\Domain\Crystallization\Values\Person\PersonValue;
use App\Domain\Crystallization\Values\Time\TimeValue;

/** Termín (CONTEXT: Termín): s kým a kdy, včetně druhu termínu. */
final readonly class AppointmentSentence implements SentenceKind
{
    public const string NAME = 'appointment';

    private SlotRules $rules;

    public function __construct()
    {
        $this->rules = new SlotRules(['time' => [new UnreadableTimeRule, new NightTimeRule, new PastTimeRule]]);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function slots(): SentenceSlots
    {
        return new SentenceSlots([SentenceSlots::WHO, 'time']);
    }

    public function valueKinds(): array
    {
        return [PersonValue::NAME, TimeValue::NAME, ClearValue::NAME];
    }

    public function questionFor(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        return $this->rules->questionFor($slot, $value, $context);
    }

    public function proposal(Block $block): BlockProposal
    {
        return new BlockProposal(self::NAME, $block->values($this->slots()->fields));
    }
}

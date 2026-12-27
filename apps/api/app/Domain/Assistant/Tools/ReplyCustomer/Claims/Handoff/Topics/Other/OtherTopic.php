<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Other;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\HandoffTopic;
use App\Domain\People\Names\NameCase;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Quotes\Discount\Discount;

/** Cokoli jiného, o čem musí rozhodnout řemeslník: odpovídá vlastními slovy. */
final readonly class OtherTopic implements HandoffTopic
{
    public function name(): string
    {
        return DecisionTopic::OTHER;
    }

    public function phrase(): array
    {
        return ['na to se zeptám %s', NameCase::Genitive];
    }

    public function withholdsReply(): bool
    {
        return false;
    }

    /** „Něco jiného“ bez slevy: druhá karta nevznikne, když se tah řemeslníka už zeptal (#830). */
    public function questionSuffices(?Discount $requested): bool
    {
        return $requested === null;
    }

    public function questionFields(?Discount $requested, ?string $quoteId): array
    {
        return [];
    }
}

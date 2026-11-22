<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Other;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\HandoffTopic;
use App\Domain\People\Names\NameCase;
use App\Domain\Proposals\Types\Question\DecisionTopic;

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
    public function questionSuffices(?int $requestedBp): bool
    {
        return $requestedBp === null;
    }

    public function questionFields(?int $requestedBp, ?string $quoteId): array
    {
        return [];
    }
}

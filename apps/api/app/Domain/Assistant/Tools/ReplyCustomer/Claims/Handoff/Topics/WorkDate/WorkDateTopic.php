<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\WorkDate;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\HandoffTopic;
use App\Domain\People\Names\NameCase;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Quotes\Discount\Discount;

/** Termín práce, který nejde domluvit přes volné časy: řemeslník odpovídá vlastními slovy. */
final readonly class WorkDateTopic implements HandoffTopic
{
    public function name(): string
    {
        return DecisionTopic::WORK_DATE;
    }

    public function phrase(): array
    {
        return ['na termín práce se zeptám %s', NameCase::Genitive];
    }

    public function withholdsReply(): bool
    {
        return false;
    }

    public function questionSuffices(?Discount $requested): bool
    {
        return false;
    }

    public function questionFields(?Discount $requested, ?string $quoteId): array
    {
        return [];
    }
}

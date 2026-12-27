<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Complaint;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\HandoffTopic;
use App\Domain\People\Names\NameCase;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Quotes\Discount\Discount;

/**
 * Reklamace (#64): Bára vinu nepřizná ani neodmítne, a to hlídá kód, ne zákaz v promptu. Zákazník proto dostane
 * jen šablonu předání, i když Bára vedle reklamace odpovídá něčím jiným; její text k reklamaci nikam nejde.
 * Volby nemá a řemeslník odpovídá vlastními slovy (tabulka zakladatele 22. 11. 2026); termín opravy pak Bára
 * nabídne přes volné časy.
 */
final readonly class ComplaintTopic implements HandoffTopic
{
    public function name(): string
    {
        return DecisionTopic::COMPLAINT;
    }

    public function phrase(): array
    {
        return ['reklamaci předám %s', NameCase::Dative];
    }

    public function withholdsReply(): bool
    {
        return true;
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

<?php

namespace App\Domain\Subscriptions\Plans\Assistant;

use App\Domain\Subscriptions\Plans\Plan;

/**
 * Jediný tarif „Parťák“, bez modulů (vize §9, `docs/vize/cena-pilotu.md` §5): 100 minut hlasu
 * v ceně, tři cenové body pilotu 390 / 690 / 990 Kč měsíčně bez DPH a výchozí strop doplatku
 * 200 Kč.
 */
final class AssistantPlan implements Plan
{
    public const string NAME = 'assistant';

    public function name(): string
    {
        return self::NAME;
    }

    public function includedMinutes(): int
    {
        return 100;
    }

    public function pricePoints(): array
    {
        return [39_000, 69_000, 99_000];
    }

    public function defaultOverageCap(): int
    {
        return 20_000;
    }
}

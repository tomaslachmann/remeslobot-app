<?php

namespace App\Domain\Rooms\Outbound\Questions;

use App\Support\Registry\NamedRegistry;

/**
 * Registr otázek řemeslníkovi po stažení odchozí zprávy.
 *
 * @extends NamedRegistry<WithdrawalQuestion>
 */
final class WithdrawalQuestions extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Otázka řemeslníkovi';
    }

    protected function type(): string
    {
        return WithdrawalQuestion::class;
    }
}

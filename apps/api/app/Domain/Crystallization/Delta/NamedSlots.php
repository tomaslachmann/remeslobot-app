<?php

namespace App\Domain\Crystallization\Delta;

/** Sloty, které jmenuje skupina oprav (nejasné z okna i otevřené u diktátu). */
final class NamedSlots
{
    /**
     * @param  list<object{slots: list<string>}>  $corrections
     * @return list<string> každý slot jednou
     */
    public static function of(array $corrections): array
    {
        /** @var list<list<string>> $named */
        $named = array_column($corrections, 'slots');

        return array_values(array_unique(array_merge(...$named)));
    }
}

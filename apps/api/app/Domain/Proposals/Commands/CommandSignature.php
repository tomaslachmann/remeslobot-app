<?php

namespace App\Domain\Proposals\Commands;

/**
 * Jediné místo, kde se rozhoduje, jestli souhlas s odloženým příkazem musí podepsat zařízení (#1498): příkaz, který
 * podpis určuje podle obsahu ({@see SignsByContent}), dostane vstup, ostatní odpoví bez něj.
 */
final class CommandSignature
{
    /** @param  array<string, mixed>  $input */
    public static function required(DeferredCommand $command, array $input): bool
    {
        return $command instanceof SignsByContent ? $command->requiresSignatureFor($input) : $command->requiresSignature();
    }
}

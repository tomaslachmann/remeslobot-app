<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;

/**
 * Testovací zápis zakázky („volná za uživatele“), který nedeklaruje zákazníka (review #348, kolo 2,
 * L1): parťáka v rozhovoru se zákazníkem se ptá jako `ConfirmUntilGranted`, takže ho
 * architektonický test deklarace zákazníka chytí.
 */
final readonly class UndeclaredJobWrite implements Action, FreeForUser
{
    public function handle(ActionContext $context): array
    {
        return ['done' => self::class];
    }
}

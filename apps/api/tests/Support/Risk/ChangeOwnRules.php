<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;

/** Testovací akce třídy rizika: změna vlastních pravidel, samostatnosti nebo přístupů parťáka. */
final readonly class ChangeOwnRules implements Action, AlwaysConfirm
{
    public function handle(ActionContext $context): array
    {
        RiskActions::$executed[] = self::class;

        return ['done' => self::class];
    }
}

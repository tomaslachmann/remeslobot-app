<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;

/** Testovací akce třídy rizika: sleva zákazníkovi. */
final readonly class GiveDiscount implements Action, AlwaysConfirm, ConcernsNoCustomer
{
    public function handle(ActionContext $context): array
    {
        RiskActions::$executed[] = self::class;

        return ['done' => self::class];
    }
}

<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;

/**
 * Testovací akce, která počítá, kolikrát se opravdu provedla.
 */
class Counter implements Action, Free
{
    public static int $executed = 0;

    public function handle(ActionContext $context): array
    {
        return ['sequence' => ++self::$executed];
    }
}

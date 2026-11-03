<?php

namespace Tests\Support\Akce;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;

/**
 * Testovací akce, která počítá, kolikrát se opravdu provedla.
 */
class Pocitadlo implements Action, Free
{
    public static int $provedeno = 0;

    public function handle(ActionContext $context): array
    {
        return ['poradi' => ++self::$provedeno];
    }
}

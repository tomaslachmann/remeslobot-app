<?php

namespace Tests\Support\Akce;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;

/**
 * Testovací akce, která počítá, kolikrát se opravdu provedla.
 */
final class Pocitadlo implements Action
{
    public static int $provedeno = 0;

    public function handle(ActionContext $context): array
    {
        return ['poradi' => ++self::$provedeno];
    }
}

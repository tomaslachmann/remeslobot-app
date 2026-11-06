<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;

/**
 * Testovací akce, která vrátí data s klíči v jiném pořadí, než je seřadí jsonb.
 */
final readonly class ReturnData implements Action, Free
{
    public function handle(ActionContext $context): array
    {
        return ['version' => 2, 'id' => 'x'];
    }
}

<?php

namespace Tests\Support\Akce;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;

/**
 * Testovací akce, která vrátí data s klíči v jiném pořadí, než je seřadí jsonb.
 */
final readonly class VratData implements Action
{
    public function handle(ActionContext $context): array
    {
        return ['version' => 2, 'id' => 'x'];
    }
}

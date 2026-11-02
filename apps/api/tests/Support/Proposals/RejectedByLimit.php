<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;

/**
 * Příkaz, který akce odmítne (jako by ho zastavila pevná hranice nebo stav).
 */
final readonly class RejectedByLimit implements Action
{
    public function handle(ActionContext $context): array
    {
        throw new Rejection('test_rejected', 'Testovací příkaz odmítnut.');
    }
}

<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;

/**
 * Příkaz, který akce odmítne (jako by ho zastavila pevná hranice nebo stav).
 */
final readonly class RejectedByLimit implements Action, Free
{
    public function handle(ActionContext $context): array
    {
        throw new Rejection('test_rejected', 'Testovací příkaz odmítnut.');
    }
}

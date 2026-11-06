<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\UserAction;

final readonly class RejectUser implements UserAction
{
    public function handle(ActionContext $context): array
    {
        throw new Rejection('invalid_user_input', 'Neplatný vstup.');
    }
}

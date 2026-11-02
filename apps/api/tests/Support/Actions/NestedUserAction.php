<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\UserAction;

/** {@see NestedAction} pro uživatelského aktéra. */
final readonly class NestedUserAction extends NestedAction implements UserAction
{
    protected function inner(): Action
    {
        return new CountingUserAction;
    }
}

<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\UserAction;

/** {@see DeleteInvocation} pro uživatelského aktéra. */
final class DeleteUserInvocation extends DeleteInvocation implements UserAction
{
    protected function table(): string
    {
        return 'user_action_invocations';
    }
}

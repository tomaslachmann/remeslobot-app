<?php

namespace Tests\Support\ActionSafety;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Facades\DB;

final class DeleteUserInvocation implements UserAction
{
    public function handle(ActionContext $context): array
    {
        DB::table('user_action_invocations')->where('id', $context->invocationId)->delete();

        return ['should_not_succeed' => true];
    }
}

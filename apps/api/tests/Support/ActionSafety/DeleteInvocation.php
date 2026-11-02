<?php

namespace Tests\Support\ActionSafety;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use Illuminate\Support\Facades\DB;

final class DeleteInvocation implements Action
{
    public function handle(ActionContext $context): array
    {
        DB::table('action_invocations')->where('id', $context->invocationId)->delete();

        return ['should_not_succeed' => true];
    }
}

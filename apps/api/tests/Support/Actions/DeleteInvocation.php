<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use Illuminate\Support\Facades\DB;

/** Smaže vlastní záznam příkazu; dokončení akce pak musí selhat. */
class DeleteInvocation implements Action, Free
{
    public function handle(ActionContext $context): array
    {
        DB::table($this->table())->where('id', $context->invocationId)->delete();

        return ['should_not_succeed' => true];
    }

    protected function table(): string
    {
        return 'action_invocations';
    }
}

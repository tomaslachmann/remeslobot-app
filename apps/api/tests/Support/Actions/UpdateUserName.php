<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Facades\DB;

final readonly class UpdateUserName implements UserAction
{
    public function __construct(public string $userId, public string $name) {}

    public function handle(ActionContext $context): array
    {
        return ['updated' => DB::table('users')->where('id', $this->userId)->update(['name' => $this->name])];
    }
}

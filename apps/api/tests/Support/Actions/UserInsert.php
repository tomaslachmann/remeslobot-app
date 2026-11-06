<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Facades\DB;

readonly class UserInsert implements UserAction
{
    /** @param array<string, mixed> $row */
    public function __construct(public string $table, public array $row) {}

    public function handle(ActionContext $context): array
    {
        DB::table($this->table)->insert($this->row);

        return [];
    }
}

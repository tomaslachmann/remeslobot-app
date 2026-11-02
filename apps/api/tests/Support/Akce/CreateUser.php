<?php

namespace Tests\Support\Akce;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\CreatesOwner;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Facades\DB;

final readonly class CreateUser implements CreatesOwner, UserAction
{
    /** @param array<string, mixed> $attributes */
    public function __construct(public array $attributes) {}

    public function handle(ActionContext $context): array
    {
        DB::table('users')->insert($this->attributes);

        return [];
    }
}

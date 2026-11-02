<?php

namespace Tests\Support\ActionSafety;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\CreatesUser;
use Illuminate\Support\Facades\DB;

final readonly class CreateUser implements CreatesUser
{
    /** @param array<string, mixed> $attributes */
    public function __construct(public array $attributes) {}

    public function handle(ActionContext $context): array
    {
        DB::table('users')->insert($this->attributes);

        return [];
    }
}

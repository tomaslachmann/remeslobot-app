<?php

namespace Tests\Support\ActionSafety;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;

final class CountingUserAction implements UserAction
{
    public static int $calls = 0;

    public function handle(ActionContext $context): array
    {
        self::$calls++;

        return [];
    }
}

<?php

namespace Tests\Support\ActionSafety;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\UserAction;

final readonly class NestedUserAction implements UserAction
{
    public function __construct(public string $innerKey) {}

    public function handle(ActionContext $context): array
    {
        return app(Actions::class)->run($context->actor, new CountingUserAction, $this->innerKey)->data;
    }
}

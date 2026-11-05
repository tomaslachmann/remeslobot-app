<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Risk\Free\Free;

/** Pustí uvnitř sebe akci {@see Counter}, s vlastním klíčem nebo bez. */
readonly class NestedAction implements Action, Free
{
    public function __construct(public ?string $innerKey) {}

    public function handle(ActionContext $context): array
    {
        return app(Actions::class)->run($context->actor, $this->inner(), $this->innerKey)->data;
    }

    protected function inner(): Action
    {
        return new Counter;
    }
}

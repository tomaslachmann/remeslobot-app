<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Risk\Free\Free;
use Tests\Support\Akce\Pocitadlo;

/** Pustí uvnitř sebe akci {@see Pocitadlo}, s vlastním klíčem nebo bez. */
readonly class NestedAction implements Action, Free
{
    public function __construct(public ?string $innerKey) {}

    public function handle(ActionContext $context): array
    {
        return app(Actions::class)->run($context->actor, $this->inner(), $this->innerKey)->data;
    }

    protected function inner(): Action
    {
        return new Pocitadlo;
    }
}

<?php

namespace Tests\Support\ActionSafety;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use Tests\Support\Akce\Pocitadlo;

final readonly class NestedAction implements Action
{
    public function __construct(public ?string $innerKey) {}

    public function handle(ActionContext $context): array
    {
        return app(Actions::class)->run($context->actor, new Pocitadlo, $this->innerKey)->data;
    }
}

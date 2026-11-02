<?php

namespace Tests\Support\ActionSafety;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Akce\Pocitadlo;

/** Test synchronizuje dvě vnější akce až po získání jejich klíčů. */
final readonly class CrossKeyAction implements Action
{
    public function __construct(public string $innerKey, public string $barrier) {}

    public function handle(ActionContext $context): array
    {
        DB::select('select pg_advisory_xact_lock_shared(hashtextextended(?, 0))', [$this->barrier]);

        return app(Actions::class)->run($context->actor, new Pocitadlo, $this->innerKey)->data;
    }
}

<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\ActionContext;
use Illuminate\Support\Facades\DB;

/** {@see NestedAction}, která vnořenou akci pustí až po bariéře: test tak srovná dvě vnější akce po získání jejich klíčů. */
final readonly class CrossKeyAction extends NestedAction
{
    public function __construct(string $innerKey, public string $barrier)
    {
        parent::__construct($innerKey);
    }

    public function handle(ActionContext $context): array
    {
        DB::select('select pg_advisory_xact_lock_shared(hashtextextended(?, 0))', [$this->barrier]);

        return parent::handle($context);
    }
}

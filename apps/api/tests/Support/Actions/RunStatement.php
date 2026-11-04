<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use Illuminate\Support\Facades\DB;

/**
 * Testovací akce: pustí jeden příkaz SQL uvnitř akce, aby šlo zkoušet triggery a pojistky
 * databáze mimo cestu zápisu modulu.
 */
final readonly class RunStatement implements Action, Free
{
    /**
     * @param  list<mixed>  $bindings
     */
    public function __construct(
        public string $sql,
        public array $bindings = [],
    ) {}

    public function handle(ActionContext $context): array
    {
        DB::statement($this->sql, $this->bindings);

        return [];
    }
}

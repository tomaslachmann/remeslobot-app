<?php

namespace Tests\Support\Akce;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use Illuminate\Support\Facades\DB;

/**
 * Testovací akce: vloží libovolný řádek, aby šlo zkoušet RLS uvnitř akce.
 */
final readonly class VlozRadek implements Action, Free
{
    /**
     * @param  array<string, mixed>  $row
     */
    public function __construct(
        public string $table,
        public array $row,
    ) {}

    public function handle(ActionContext $context): array
    {
        DB::table($this->table)->insert($this->row);

        return [];
    }
}

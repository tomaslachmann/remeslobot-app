<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use Illuminate\Support\Facades\DB;

/**
 * Testovací akce, která se uvnitř pokusí mazat v jiné firmě přepnutím `app.company_id`
 * přímo v databázi, mimo `CompanyContext` (ten přepnutí firmy uvnitř `run()` nedovolí).
 */
final readonly class DeleteInOtherCompany implements Action, Free
{
    public function __construct(
        public string $otherCompany,
    ) {}

    public function handle(ActionContext $context): array
    {
        DB::select("select set_config('app.company_id', ?, true)", [$this->otherCompany]);
        DB::table('memberships')->delete();

        return [];
    }
}

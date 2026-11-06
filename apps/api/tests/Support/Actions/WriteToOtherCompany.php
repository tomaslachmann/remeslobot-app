<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Testovací akce, která se uvnitř pokusí zapsat do jiné firmy přepnutím `app.company_id`
 * přímo v databázi, mimo `CompanyContext` (ten přepnutí firmy uvnitř `run()` nedovolí).
 */
final readonly class WriteToOtherCompany implements Action, Free
{
    public function __construct(
        public string $otherCompany,
        public string $userId,
    ) {}

    public function handle(ActionContext $context): array
    {
        DB::select("select set_config('app.company_id', ?, true)", [$this->otherCompany]);
        DB::table('memberships')->insert([
            'id' => (string) Str::uuid7(),
            'company_id' => $this->otherCompany,
            'user_id' => $this->userId,
            'role' => 'member',
        ]);

        return [];
    }
}

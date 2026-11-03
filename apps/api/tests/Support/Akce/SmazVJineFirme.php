<?php

namespace Tests\Support\Akce;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use Illuminate\Support\Facades\DB;

/**
 * Testovací akce, která se uvnitř pokusí mazat v jiné firmě přepnutím `app.company_id`
 * přímo v databázi, mimo `CompanyContext` (ten přepnutí firmy uvnitř `run()` nedovolí).
 */
final readonly class SmazVJineFirme implements Action, Free
{
    public function __construct(
        public string $jinaFirma,
    ) {}

    public function handle(ActionContext $context): array
    {
        DB::select("select set_config('app.company_id', ?, true)", [$this->jinaFirma]);
        DB::table('memberships')->delete();

        return [];
    }
}

<?php

namespace Tests\Support\Akce;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Testovací akce, která se uvnitř pokusí mazat v jiné firmě přepnutím kontextu.
 */
final readonly class SmazVJineFirme implements Action
{
    public function __construct(
        public string $jinaFirma,
    ) {}

    public function handle(ActionContext $context): array
    {
        CompanyContext::run($this->jinaFirma, fn () => DB::table('memberships')->delete());

        return [];
    }
}

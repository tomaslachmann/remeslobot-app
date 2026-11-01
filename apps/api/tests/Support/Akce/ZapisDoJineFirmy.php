<?php

namespace Tests\Support\Akce;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Testovací akce, která se uvnitř pokusí zapsat do jiné firmy přepnutím kontextu.
 */
final readonly class ZapisDoJineFirmy implements Action
{
    public function __construct(
        public string $jinaFirma,
        public string $userId,
    ) {}

    public function handle(ActionContext $context): array
    {
        CompanyContext::run($this->jinaFirma, fn () => DB::table('memberships')->insert([
            'id' => (string) Str::uuid7(),
            'company_id' => $this->jinaFirma,
            'user_id' => $this->userId,
            'role' => 'member',
        ]));

        return [];
    }
}

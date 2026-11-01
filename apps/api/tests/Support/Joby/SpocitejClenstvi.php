<?php

namespace Tests\Support\Joby;

use App\Domain\Company\Membership;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Testovací job: v kontextu firmy spočítá členství přes Eloquent i přes RLS.
 */
final class SpocitejClenstvi implements ShouldQueue
{
    use Queueable;

    /** @var list<array{string, array{eloquent: int, sql: int}}> */
    public static array $vysledky = [];

    public function __construct(public string $companyId) {}

    public function handle(): void
    {
        self::$vysledky[] = [$this->companyId, CompanyContext::run($this->companyId, fn () => [
            'eloquent' => Membership::query()->count(),
            'sql' => DB::table('memberships')->count(),
        ])];
    }
}

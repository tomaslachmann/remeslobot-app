<?php

namespace Tests\Support\Calendar;

use App\Domain\Company\Company;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\CompanyActions;

/** Řádek soukromého kalendáře člena (`busy_times`, `absences`) pro testy databázových zdrojů (#603). */
final class MemberCalendarRows
{
    /** @param  array<string, mixed>  $data */
    public static function insert(Company $company, string $membershipId, string $table, array $data): void
    {
        CompanyActions::run($company, new InsertRow($table, [
            'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'membership_id' => $membershipId, ...$data,
        ]));
    }
}

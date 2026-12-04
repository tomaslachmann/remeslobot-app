<?php

namespace App\Domain\Sms\Usage;

use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Souhrn měření SMS na firmu za kalendářní měsíc ve dnech firmy (#1035): počet SMS, částí a cena. Pro provozovatele,
 * napříč firmami, proto čte retenční role (obchází RLS, smí číst `sms_usages`); výsledek nenese číslo ani text.
 */
final class MonthlySmsUsage
{
    /** @return list<CompanySmsUsage> */
    public function forMonth(CarbonImmutable $month): array
    {
        $first = $month->startOfMonth();
        /** @var list<object{company_id: string, currency: string|null, messages: int|string, parts: int|string, price_micro: int|string, unpriced: int|string}> $rows */
        $rows = DB::connection(Connections::RETENTION)->select(<<<'SQL'
            select company_id, currency, count(*) as messages, coalesce(sum(parts), 0) as parts,
                   coalesce(sum(price_micro), 0) as price_micro, count(*) filter (where price_micro is null) as unpriced
            from sms_usages
            where local_date >= ? and local_date < ?
            group by company_id, currency
            order by company_id, currency
            SQL, [$first->toDateString(), $first->addMonth()->toDateString()]);

        $byCompany = [];
        foreach ($rows as $row) {
            $company = (string) $row->company_id;
            $before = $byCompany[$company] ?? new CompanySmsUsage($company, 0, 0, 0, []);
            $byCompany[$company] = new CompanySmsUsage(
                $company,
                $before->messages + (int) $row->messages,
                $before->parts + (int) $row->parts,
                $before->unpriced + (int) $row->unpriced,
                $row->currency === null ? $before->costMicro : [...$before->costMicro, (string) $row->currency => (int) $row->price_micro],
            );
        }

        return array_values($byCompany);
    }
}

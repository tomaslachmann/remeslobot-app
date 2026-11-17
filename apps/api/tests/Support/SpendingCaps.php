<?php

namespace Tests\Support;

use App\Domain\Company\Company;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;

/**
 * Útrata firmy za model pro testy stropů (návrh §1.6): skutečný agregát útraty a kurz ČNB, nad
 * kterými počítá port `SpendingCap`. Zapisuje vlastník, ať test nezávisí na RLS.
 */
final class SpendingCaps
{
    /** Kurz 20 Kč/USD: 1 Kč = 50 000 mikro-USD. */
    private const int MICRO_USD_PER_CROWN = 50_000;

    /** Firma dnes (den firmy) utratila za model `$crowns` Kč; kurz platí od minulého měsíce. */
    public static function spent(Company $company, int $crowns): void
    {
        $today = $company->today();
        DB::connection(Connections::OWNER)->table('usd_exchange_rates')
            ->insertOrIgnore(['valid_on' => (string) $today->firstOfMonth()->previous(), 'amount' => 1, 'rate_millicrowns' => 20_000]);
        CompanySpends::table()->insert([
            'company_id' => $company->id, 'local_date' => (string) $today, 'mode' => 'tradesman',
            'cost_microusd' => $crowns * self::MICRO_USD_PER_CROWN, 'estimated_calls' => 0, 'unknown_usage_calls' => 0,
        ]);
    }
}

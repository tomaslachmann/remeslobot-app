<?php

namespace App\Domain\Rooms\Deliveries;

use Illuminate\Support\Facades\DB;

/**
 * Evidence doručení webhooků poskytovatelů (#241): zpráva poskytovatele patří firmě, která ji dostala
 * poprvé. Zopakovaný webhook tak po změně přidělení čísla nedojde do druhé firmy. Evidence je mimo RLS
 * a bez osobních údajů (jen poskytovatel, jeho ID zprávy a firma); čte a zapisuje ji jen úzká funkce
 * `inbound_delivery_company`. Společná pro kanály (SMS #241, e-mail #242).
 */
final class InboundDeliveries
{
    /**
     * Firma, které zpráva patří: zapsaná dřív, jinak `$candidate`, který se tím zapíše.
     * `null`, když zprávu žádná firma nedostala a kandidát není.
     */
    public function companyFor(string $provider, string $providerMessageId, ?string $candidate): ?string
    {
        $company = DB::scalar('select public.inbound_delivery_company(?, ?, ?)', [$provider, $providerMessageId, $candidate]);

        return is_string($company) ? $company : null;
    }
}

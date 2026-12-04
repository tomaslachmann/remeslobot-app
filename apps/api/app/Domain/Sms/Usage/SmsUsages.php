<?php

namespace App\Domain\Sms\Usage;

use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Zápis měření odchozí SMS (`sms_usages`, #1035): počet částí a cena na firmu, jen sledování. Jeden řádek na pokus
 * (reference `{message_id}:{attempt}`), zápis je idempotentní a na pořadí odeslání a doručenky nezáleží: doručenka
 * může dorazit dřív, než se zapíše odeslání (Vonage posílá `submitted` za pár sekund).
 *
 * Počet částí z doručenky má přednost před spočítaným ({@see SmsParts}); cena a měna přicházejí jen z doručenky.
 * Den firmy určí databáze z pásma firmy při prvním zápisu.
 */
final class SmsUsages
{
    public const string PROVIDER = 'provider';

    public const string COMPUTED = 'computed';

    /** Délka sloupce `reference`; delší reference (cizí `client_ref`) se nezapíše, ať zápis neskončí výjimkou databáze. */
    private const int MAX_REFERENCE = 80;

    /**
     * Odeslání: počet částí spočítaný z textu, dokud doručenka nepřijde. Selhání zápisu odeslání nezastaví
     * (SMS už odešla, měření je jen pomůcka): nahlásí se.
     */
    public function recordSent(string $companyId, string $reference, string $text): void
    {
        try {
            $this->upsert($companyId, $reference, new ProviderUsage(parts: SmsParts::count($text)), self::COMPUTED);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Doručenka: počet částí a cena od poskytovatele; co nenese, zůstane, jak bylo. Výjimku předá volajícímu (webhook se zopakuje). */
    public function recordReceipt(string $companyId, string $reference, ProviderUsage $usage): void
    {
        $this->upsert($companyId, $reference, $usage, self::PROVIDER);
    }

    private function upsert(string $companyId, string $reference, ProviderUsage $usage, string $source): void
    {
        if (strlen($reference) > self::MAX_REFERENCE) {
            Log::warning('Reference SMS je delší, než se vejde do měření, měření se nezapíše.', ['length' => strlen($reference)]);

            return;
        }
        $fromProvider = $source === self::PROVIDER;
        // Odeslání jen doplní, co chybí; doručenka přepíše počet částí spočítaný z textu a doplní cenu.
        $update = $fromProvider ? <<<'SQL'
            parts = coalesce(excluded.parts, u.parts),
            parts_source = case when excluded.parts is not null then excluded.parts_source else u.parts_source end,
            price_micro = coalesce(excluded.price_micro, u.price_micro),
            currency = coalesce(excluded.currency, u.currency)
            SQL : <<<'SQL'
            parts = coalesce(u.parts, excluded.parts),
            parts_source = coalesce(u.parts_source, excluded.parts_source)
            SQL;

        CompanyContext::run($companyId, fn () => DB::connection(Connections::LOG)->insert(<<<SQL
            insert into sms_usages as u (company_id, reference, local_date, parts, parts_source, price_micro, currency)
            values (
                ?, ?,
                (select (now() at time zone c.timezone)::date from companies c where c.id = ?),
                ?, ?, ?, ?
            )
            on conflict (company_id, reference) do update set {$update}
            SQL, [
            $companyId,
            $reference,
            $companyId,
            $usage->parts,
            $usage->parts === null ? null : $source,
            $usage->priceMicro,
            $usage->currency,
        ]), Connections::LOG);
    }
}

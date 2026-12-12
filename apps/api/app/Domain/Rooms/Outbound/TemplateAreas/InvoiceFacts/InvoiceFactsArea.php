<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\InvoiceFacts;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;

/**
 * Úzká oblast: částka a splatnost faktury, kterou firma zákazníkovi vystavila, řečená v odpovědi na jeho dotaz.
 * Zakladatel 11. 12. 2026 (#1930): „Vlastní úzká dohoda o fakturách (Doporučeno)“, ne celá oblast peněz
 * ({@see MoneyArea}), která zůstává bez výchozí dohody. Žádná šablona sem nepatří a akce taky ne; na potvrzení, dokud
 * řemeslník oblast nepovolí, jako ostatní oblasti. Nová firma ji má povolenou výchozí dohodou.
 */
final readonly class InvoiceFactsArea implements ConfirmUntilGranted, TemplateArea
{
    public const string NAME = 'invoice_facts';

    public function name(): string
    {
        return self::NAME;
    }

    public function about(): string
    {
        return 'o částce a splatnosti vystavené faktury';
    }

    /**
     * Jen tvrzení o vystavené faktuře v odpovědi zákazníkovi ({@see InInvoiceFactsArea}). Zařadit sem další typ (platbu,
     * vystavení dokladu) potřebuje rozhodnutí zakladatele: výchozí dohoda nové firmy by ho pustila bez ptaní.
     */
    public function markers(): array
    {
        return [InInvoiceFactsArea::class];
    }
}

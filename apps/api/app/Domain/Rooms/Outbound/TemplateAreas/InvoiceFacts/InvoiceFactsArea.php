<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\InvoiceFacts;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rules\Kinds\AreaWords;
use App\Domain\Rules\Kinds\Spoken;

/**
 * Úzká oblast: částka, splatnost a položky faktury, kterou firma zákazníkovi vystavila, řečené v odpovědi na jeho
 * dotaz. Položky (tvrzení `invoice_lines`, #635) sem patří rozhodnutím zakladatele 17. 12. 2026 („Kontrolované sdělení
 * o faktuře umí říct i položky (název, množství, cena doplní kód).“); věta dohody je proto říká (review #2099 S3,
 * rozhodl orchestrátor).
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
        return 'o částce, splatnosti a položkách vystavené faktury';
    }

    /**
     * Jen tvrzení o vystavené faktuře v odpovědi zákazníkovi ({@see InInvoiceFactsArea}): částka a splatnost (`invoice`)
     * a položky (`invoice_lines`, rozhodnutí výše). Zařadit sem další typ (platbu, vystavení dokladu) potřebuje
     * rozhodnutí zakladatele: výchozí dohoda nové firmy by ho pustila bez ptaní; věta {@see about()} pak musí říct i jeho.
     */
    public function markers(): array
    {
        return [InInvoiceFactsArea::class];
    }

    public function words(): AreaWords
    {
        return new AreaWords(
            'u částky, splatnosti a položek faktury',
            'u částky, splatnosti a položek faktury',
            'částku, splatnost a položky faktury',
            new Spoken('zákazníkům {sama} psal{a} částku, splatnost a položky faktury', 'zákazníkům {sama} píšu částku, splatnost a položky faktury'),
            new Spoken('zákazníkům částku, splatnost a položky faktury {sama} nepsal{a}', 'zákazníkům částku, splatnost a položky faktury {sama} nepíšu'),
            new Spoken('zákazníkům mohl{a} psát částku, splatnost a položky faktury', 'zákazníkům můžu psát částku, splatnost a položky faktury'),
        );
    }
}

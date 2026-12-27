<?php

namespace App\Domain\Documents\Drafts\FromQuote;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use Illuminate\Support\Facades\DB;

/**
 * Položky konceptu faktury z přijaté nabídky (#1539, UC-7 story #47): položky verze, kterou zákazník přijal
 * (`accepted_revision_id`, ADR 0006), jako položky konceptu ({@see DraftLine}) se vším, co verze o položce ví: název,
 * množství, jednotka, cena za jednotku, kód sazby, původ, odkaz do ceníku a odhad sazby. Cena je cena z verze, ne
 * z dnešního ceníku; sazbu v procentech ke dni plnění faktury spočítá až `DocumentTotals` při zápisu konceptu
 * (`ReviseInvoiceDraft`), stejně jako u každé jiné položky konceptu. Druhý výpočet ani druhá validace tu nejsou.
 *
 * Cena za jednotku platí v základu ceny verze (`price_basis`). Když firma od nabídky přešla na jiný základ (bez DPH ↔
 * s DPH), stejné číslo by znamenalo jinou částku: položky se nepřevezmou a nic se nedopočítává. Že firma mezitím
 * přestala nebo začala být plátcem, odmítne až ocenění položek konceptu (sazba, kterou firma nesmí použít).
 * K zakázce s přijatou nabídkou se slevou (#2444) se faktura zatím nepřipraví vůbec ({@see self::assertInvoiceable()}).
 * Volá se v kontextu firmy; nabídku cizí firmy RLS nevrátí.
 *
 * @phpstan-import-type StoredLine from DraftLine
 */
final class AcceptedQuoteLines
{
    public const string NOT_ACCEPTED = 'quote_not_accepted';

    public const string PRICE_BASIS_CHANGED = 'quote_price_basis_changed';

    public const string DISCOUNTED = 'quote_discounted';

    /**
     * K zakázce, jejíž přijatá nabídka má slevu, se faktura zatím nepřipraví vůbec: ani z položek nabídky, ani
     * z nadiktovaných (zakladatel 27. 12. 2026: „Odmítat úplně“), a nepřiřadí se k ní ani se u ní nevystaví faktura
     * připravená dřív (týž den: „Zablokovat, touto větou“). Jediné místo toho pravidla; větu čte i řemeslník na kartě.
     * TODO(#2444): zruší navazující PR, které slevu z nabídky přenese do faktury, dobropisu a protokolu.
     *
     * @throws Rejection {@see self::DISCOUNTED}
     */
    public static function assertInvoiceable(string $jobId): void
    {
        if (array_any(SentQuotes::acceptedOfJob($jobId), fn (QuoteRevision $revision): bool => $revision->discounts !== [])) {
            throw new Rejection(self::DISCOUNTED, 'K téhle zakázce zákazník přijal nabídku se slevou a fakturu k ní zatím vystavit neumím: sleva by v ní chyběla.');
        }
    }

    /**
     * @return non-empty-list<DraftLine> položky přijaté verze v pořadí nabídky
     *
     * @throws Rejection {@see self::NOT_ACCEPTED}, {@see self::PRICE_BASIS_CHANGED}, {@see self::DISCOUNTED}
     */
    public static function of(Quote $quote): array
    {
        // Přijatou verzi má jen nabídka ve stavu `accepted` (CHECK `quotes_acceptance_check`); druhá kontrola stavu by
        // byla nadbytečná (review #2032, mutace 1).
        $revision = $quote->accepted_revision_id === null ? null : QuoteRevision::query()->find($quote->accepted_revision_id);
        if ($revision === null) {
            throw new Rejection(self::NOT_ACCEPTED, 'Nabídku zákazník nepřijal, položky z ní se do faktury nepřevezmou.');
        }
        self::assertInvoiceable($quote->job_id);
        if ($revision->price_basis !== Company::current()->getAttribute('price_basis')) {
            throw new Rejection(self::PRICE_BASIS_CHANGED, 'Firma od nabídky změnila, jestli ceny zadává s DPH, nebo bez; ceny z nabídky se proto nepřevezmou.');
        }
        /** @var list<StoredLine> $rows */
        $rows = DB::table('quote_lines')->where('revision_id', $revision->id)->orderBy('position')
            ->get(DraftLine::FIELDS)
            ->map(fn (object $row) => (array) $row)->values()->all();
        // Odeslaná verze má aspoň jednu položku (CHECK `quote_lines_required`).
        /** @var non-empty-list<DraftLine> $lines */
        $lines = array_map(DraftLine::fromRow(...), $rows);

        return $lines;
    }
}

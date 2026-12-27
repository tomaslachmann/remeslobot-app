<?php

namespace App\Domain\Documents\Drafts\FromQuote;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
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
 * Z nabídky se slevou (řádek slevy, #2444) se položky zatím nepřevezmou vůbec.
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
        if ($revision->price_basis !== Company::current()->getAttribute('price_basis')) {
            throw new Rejection(self::PRICE_BASIS_CHANGED, 'Firma od nabídky změnila, jestli ceny zadává s DPH, nebo bez; ceny z nabídky se proto nepřevezmou.');
        }
        /** @var list<StoredLine> $rows */
        $rows = DB::table('quote_lines')->where('revision_id', $revision->id)->orderBy('position')
            ->get(DraftLine::FIELDS)
            ->map(fn (object $row) => (array) $row)->values()->all();
        // TODO(#2444): fakturu, dobropis k ní a předávací protokol z nabídky s řádkem slevy doplní navazující PR; do té
        // doby by faktura slevu ztratila, nebo by dobropis vrátil víc, než zákazník zaplatil.
        if (array_any($rows, fn (array $row): bool => $row['origin'] === QuoteLine::DISCOUNT)) {
            throw new Rejection(self::DISCOUNTED, 'Přijatá nabídka má slevu a fakturu z nabídky se slevou zatím vystavit neumím, položky z ní se proto nepřevezmou.');
        }
        // Odeslaná verze má aspoň jednu položku (CHECK `quote_lines_required`).
        /** @var non-empty-list<DraftLine> $lines */
        $lines = array_map(DraftLine::fromRow(...), $rows);

        return $lines;
    }
}

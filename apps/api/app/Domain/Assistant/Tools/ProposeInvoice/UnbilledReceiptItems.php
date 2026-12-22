<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Costs\Cost;
use App\Domain\Costs\Receipts\Lines\ReceiptLines;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\Sources\BilledCosts;
use App\Domain\Drawer\Records\Costs\CostsRecordKind;

/**
 * Nová položka konceptu faktury zakázky bez zdroje vedle položek účtenek téže zakázky, které zatím nikde přeúčtované
 * nejsou (živá zkouška 33, #1465): po doptání na prodejní cenu („vezmi to z ceníku“) poslal model položku jen s
 * položkou ceníku a zdroj z účtenky vypustil, ačkoli ho v paměti nástrojů měl; koncept pak byl bez zdroje a táž
 * položka účtenky šla přeúčtovat podruhé. Kód nepáruje názvy (ADR 0041): řekne jen strukturovaný fakt, které položky
 * jsou nové a bez nákladu a které položky účtenek zakázky jsou volné, a model posoudí, jestli k sobě patří.
 * Nová je položka, kterou koncept dosud neměl pod týmž názvem a položkou ceníku (identita jako {@see ReplacedLines}).
 * Volá se ve firmě tahu po zápisu, takže položky přeúčtované právě teď už volné nejsou ({@see BilledCosts}).
 */
final class UnbilledReceiptItems
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAID = ' Nové položky %s nejsou vedené z žádného nákladu, a u zakázky jsou položky účtenek, které zatím na žádné faktuře nejsou: %s. '
        .'Je-li některá z nových položek z té účtenky, pošli propose_invoice znovu s invoice_id, version a u té položky s cost_id a receipt_item, jinak by ji šlo přeúčtovat podruhé; když ne, nech to tak.';

    /** Jedna účtenka ve výčtu: dodavatel, den nákupu, adresa nákladu a volné položky („2 Lepidlo“). */
    private const string RECEIPT = 'účtenka %s z %s (%s): %s';

    /** Pole, podle kterých má koncept položku už dřív (jako u zmizelých položek). */
    private const array IDENTITY = ['name', 'price_list_item_id'];

    /**
     * @param  list<DraftLine>  $before  položky konceptu před zápisem
     * @param  list<DraftLine>  $after  zapsaný úplný seznam (se zdroji převzatými serverem)
     */
    public static function sentence(Document $draft, array $before, array $after): string
    {
        $new = array_filter($after, fn (DraftLine $line) => ! $line->sourced()
            && array_filter($before, fn (DraftLine $old) => array_intersect(self::IDENTITY, $line->changedFields($old)) === []) === []);
        if ($draft->job_id === null || $new === []) {
            return '';
        }
        $costs = Cost::query()->where('job_id', $draft->job_id)->whereNull('cancelled_at')->whereNotNull('file_id')->orderBy('purchased_on')->orderBy('id')->get()->values()->all();
        $billed = BilledCosts::lines(array_values(array_map(fn (Cost $cost) => $cost->id, $costs)));
        $receipts = array_filter(array_map(fn (Cost $cost) => self::receipt($cost, $billed), $costs));

        return $receipts === [] ? '' : sprintf(self::SAID, implode(', ', array_map(fn (DraftLine $line) => "„{$line->name}“", $new)), implode('; ', $receipts));
    }

    /**
     * Volné položky účtenky nákladu `$cost` ve výčtu, nebo `null`, když volnou nemá (náklad přeúčtovaný celý počítá
     * za přeúčtované všechny, {@see BilledCosts::clashes()}).
     *
     * @param  list<array{cost_id: string, receipt_line_id: string|null, document_id: string, issued: bool}>  $billed
     */
    private static function receipt(Cost $cost, array $billed): ?string
    {
        $free = array_filter(ReceiptLines::stored($cost->id, (string) $cost->file_id), fn (array $line) => array_filter($billed, fn (array $row) => BilledCosts::clashes($cost->id, $line['id'], $row)) === []);
        if ($free === []) {
            return null;
        }

        return sprintf(self::RECEIPT, $cost->supplier ?? $cost->description ?? '', $cost->purchased_on ?? '', CostsRecordKind::NAME.'/'.$cost->id, implode(', ', array_map(fn (array $line) => trim("{$line['position']} {$line['name']}"), $free)));
    }
}

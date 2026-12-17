<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\SaidPrices;

use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Context\Dossier\OpenItems\Documents\FocusDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\PriceList\PriceListRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Units\Unit;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Postřeh „řečená cena jiná než ceník“ (#1224, smyčka učení #1207; zakladatel 25. 11. 2026: „Ano, po faktuře z věty“):
 * řádek faktury, na kterém řemeslník řekl cenu položky ceníku jinou, než je v ceníku teď (`origin = said` s odkazem
 * na položku, ve stejné jednotce; jiná jednotka je jiná položka). Kód jen položí vedle sebe dvě částky (`said`,
 * `listed`, k vyslovení jako ostatní částky modelu) a odkaz na položku (`item`); jestli se stejná cena opakuje a zda
 * ceník změnit, pozná model (ADR 0041, 0044), kód nic nepočítá na „vzor“ ani nečte názvy řádků. Cena shodná
 * s ceníkem ve složce není. Jen potvrzené položky: nepotvrzenou Bára cenou nezmění.
 *
 * Řádek nese čas vystavení dokladu (u konceptu jeho vzniku) a odkaz na doklad. Doklady podle ohniska
 * ({@see FocusDocuments}), u firmy všechny, kde se vzor hledá. Jen faktury: dobropis cenu neříká.
 * TODO(#1528): řečenou cenu v nabídce přidá rozšíření tohoto zdroje, až se bude číst.
 *
 * @phpstan-import-type Observation from ObservationSource
 */
final readonly class SaidPrices implements ObservationSource
{
    public const string NAME = 'said_prices';

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        $documents = FocusDocuments::of($focus, Document::query()->where('doc_type', InvoiceType::NAME));
        if ($documents === null || $limit <= 0) {
            return [];
        }
        $at = 'coalesce(documents.issued_at, documents.created_at)';
        /** @var list<object{document_id: string, unit: string, said: int|string, currency: string, item_id: string, name: string, listed: int|string, at: string}> $lines řádky dotazu níž */
        $lines = DB::table('document_lines')
            ->joinSub($documents->select('documents.id', 'documents.company_id', 'documents.issued_at', 'documents.created_at', 'documents.price_basis'), 'documents', 'documents.id', '=', 'document_lines.document_id')
            ->join('price_list_items as items', fn (JoinClause $join) => $join->on('items.id', '=', 'document_lines.price_list_item_id')->on('items.company_id', '=', 'document_lines.company_id'))
            ->join('companies', 'companies.id', '=', 'documents.company_id')
            ->where('document_lines.origin', 'said')
            // Vystavený doklad nese základ ceny z doby vystavení; po změně základu firmy by cena z něj s ceníkem nesouvisela.
            ->whereRaw('coalesce(documents.price_basis, companies.price_basis) = companies.price_basis')
            ->where('items.state', 'confirmed')
            ->whereColumn('items.unit', 'document_lines.unit')
            ->whereColumn('items.unit_price', '<>', 'document_lines.unit_price')
            ->whereRaw("{$at} >= ?", [$since])
            ->orderByRaw("{$at} desc")->orderByDesc('documents.id')->orderByDesc('document_lines.position')->limit($limit)
            ->get(['document_lines.document_id', 'document_lines.unit', 'document_lines.unit_price as said', 'document_lines.currency',
                'items.id as item_id', 'items.name', 'items.unit_price as listed', DB::raw("{$at} as at")])->all();

        $rows = array_map(function (object $line) use ($timezone): array {
            $unit = Unit::from($line->unit);

            return [
                'at' => IsoTimeRange::instantIn(CarbonImmutable::parse($line->at), $timezone),
                'ref' => (new RecordAddress(InvoicesRecordKind::NAME, $line->document_id))->toString(),
                'item' => (new RecordAddress(PriceListRecordKind::NAME, $line->item_id))->toString(),
                'name' => $line->name,
                'said' => PriceListItem::spokenPrice((int) $line->said, $line->currency, $unit),
                'listed' => PriceListItem::spokenPrice((int) $line->listed, $line->currency, $unit),
            ];
        }, array_reverse($lines));

        return $rows;
    }
}

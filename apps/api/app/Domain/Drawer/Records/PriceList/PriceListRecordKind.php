<?php

namespace App\Domain\Drawer\Records\PriceList;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Drawer\Records\AppOnly;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\NothingToExclude;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\PriceList\Uses\PriceListUses;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;
use WeakMap;

/**
 * Druh záznamu `price_list` (#294): položky ceníku (CONTEXT: Položka ceníku). Hledá se v názvu;
 * filtruje se podle stavu, tedy jestli řemeslník položku potvrdil. Vyřazenou položku (#525) vrátí jen filtr
 * stavu `retired` a čtení podle adresy, kde je stav vidět. Řádek nese cenu s jednotkou
 * a ve `status` stav položky: nepotvrzená je odlišená, zákazníkovi z ní parťák
 * nic neřekne (CONTEXT: Ceník).
 *
 * Celá položka nese i `quotes_count`, v kolika nabídkách s odeslanou verzí je (#1295, počítá se dotazem). Řádek
 * nese pro aplikaci v `price_list_item.uses`, kolikrát byla položka použita v odeslaných nabídkách a vystavených
 * dokladech (#1553, „použito N×“); model ho v řádku nedostane, hledání pro Báru se nemění.
 * TODO(#523): pracovník bez práva na finance ceník zatím čte jako každý člen; omezení přijde
 * s rolemi.
 *
 * @implements RecordKind<PriceListItem>
 */
final readonly class PriceListRecordKind implements NothingToExclude, RecordKind
{
    public const string NAME = 'price_list';

    private const string STATE = 'state';

    /**
     * Použití položek, které vrátil dotaz ze {@see source()}, načtená naráz pro celou stránku.
     *
     * @var WeakMap<PriceListItem, int>
     */
    private WeakMap $uses;

    public function __construct()
    {
        $this->uses = new WeakMap;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'price_list';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema([
            self::STATE => FilterSchema::oneOf(array_column(PriceListItemState::cases(), 'value'), 'Jestli řemeslník položku potvrdil: confirmed potvrzená (parťák z ní smí počítat), unconfirmed čeká na potvrzení, retired je z ceníku vyřazená (neplatí, zůstává kvůli historii). Bez filtru se vyřazené položky nevrací, jen s filtrem retired.'),
        ]);
    }

    /**
     * Jen pro čtení v Šuplíku. Neúplný řádek zůstane v podkladu fotky, takže z něj nejde
     * vystavit doklad ani ho potvrdit. Společný dotaz drží stránkování, hledání i filtr stavu.
     *
     * @return Builder<PriceListItem>
     */
    private static function withUnreadable(): Builder
    {
        $items = DB::table('price_list_items')->selectRaw('id, company_id, name, unit, unit_price, currency, vat_code, state, origin, created_at, null::text as note');
        $drafts = DB::table('price_list_photos')->crossJoin(DB::raw('lateral jsonb_array_elements(lines) with ordinality as draft(line, position)'))
            ->whereRaw("line->>'note' is not null")
            ->selectRaw(<<<'SQL'
                (line->>'id')::uuid, company_id, coalesce(line->>'name', 'Řádek ' || position),
                line->>'unit', (line->>'unit_price')::bigint, 'CZK', null, line->>'state', 'photo', created_at, line->>'note'
                SQL);

        return PriceListItem::query()->fromSub($items->unionAll($drafts), 'price_list_items');
    }

    public function source(Actor $actor): Builder
    {
        // Počty použití dostanou naráz všechny položky, které dotaz vrátí, ne každý řádek zvlášť.
        return self::withUnreadable()->afterQuery(function (Collection $result): void {
            /** @var list<PriceListItem> $items */
            $items = array_values($result->all());
            $uses = PriceListUses::of(array_map(fn (PriceListItem $item) => $item->id, $items));
            foreach ($items as $item) {
                $this->uses[$item] = $uses[$item->id] ?? 0;
            }
        });
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $found = $this->filtered($text->apply($records, ['name']), $query)->orderByDesc('created_at')->orderByDesc('id');

        return $query->top($found, fn (PriceListItem $item) => $this->row($item));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return $query->page($this->filtered($records, $query), fn (PriceListItem $item) => $this->row($item));
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        // Mimo zdroj druhu: jeho `afterQuery` by načetl počty pro řádek, které celá položka nepotřebuje. Ceník nic
        // nevyřazuje (`NothingToExclude`), firmu drží `BelongsToCompany` i RLS.
        $item = self::withUnreadable()->find($address->id);

        if ($item === null) {
            return null;
        }

        if ($item->getAttribute('note') !== null) {
            return [
                'address' => $address->toString(), 'name' => $item->name, 'state' => $item->state->value,
                'origin' => $item->origin->value, 'note' => $item->getAttribute('note'),
                'unit' => $item->getRawOriginal('unit'),
                'unit_price' => $item->getRawOriginal('unit_price') === null ? null : SpokenAmount::of($item->unit_price, $item->currency),
            ];
        }

        return [
            'address' => $address->toString(),
            'name' => $item->name,
            'unit' => $item->unit->value,
            'unit_price' => SpokenAmount::of($item->unit_price, $item->currency),
            'vat_code' => $item->vat_code,
            'state' => $item->state->value,
            'origin' => $item->origin->value,
            'quotes_count' => PriceListUses::inQuotes([$item->id])[$item->id] ?? 0,
        ];
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->row($record);
    }

    public function measures(): array
    {
        return [];
    }

    public function excluded(Builder $query, Actor $actor): Builder
    {
        return $query;
    }

    public function nothingToExcludeBecause(): string
    {
        return 'Ceník nenese omezení zpracování a do rolí (#523) ho čte každý člen firmy; firmu drží BelongsToCompany.';
    }

    /**
     * @param  Builder<PriceListItem>  $records
     * @return Builder<PriceListItem>
     */
    private function filtered(Builder $records, RecordQuery $query): Builder
    {
        // Vyřazená položka (#525) v ceníku neplatí: výpis, hledání i počet na dlaždici ji vrátí jen s výslovným filtrem.
        if ($query->filter(self::STATE) !== null) {
            $records->where('state', $query->filter(self::STATE));
        } else {
            $records->where('state', '!=', PriceListItemState::Retired);
        }

        return $records;
    }

    /**
     * Podtitul je cena v jednotce položky („350 Kč/m²“). Počet použití je jen pro aplikaci; nulu aplikace neukáže.
     */
    private function row(PriceListItem $item): RecordRow
    {
        return new RecordRow(
            new RecordAddress(self::NAME, $item->id),
            $item->name,
            $item->getAttribute('note') === null ? $item->spokenUnitPrice() : 'nečitelné',
            $item->created_at?->toImmutable()->setTimezone(Company::current()->timezone->name),
            $item->state->value,
            origin: $item->origin === PriceListItemOrigin::Photo ? 'z fotky faktury' : null,
            priceListItem: AppOnly::each([
                'uses' => $this->uses[$item] ?? throw new LogicException("Položka ceníku {$item->id} nepřišla z dotazu druhu, použití nejsou načtená."),
            ]),
        );
    }
}

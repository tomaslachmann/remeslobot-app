<?php

namespace App\Domain\Documents\CreditNotes\Remaining;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\CreditNotes\InvoiceCredits;
use App\Domain\Documents\Document;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\RecapRow;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\DiscountLines;
use App\Domain\Units\Unit;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Co z vystavené faktury po opravách zbývá: zbylé množství a částka každého řádku, díl slev, který ke zbytku patří, a
 * kolik peněz za položku jde ještě vrátit. Neměnný stav: oprava ({@see self::credited()}) vrátí nový. Jestli je oprava
 * přípustná a jak z ní vznikne doklad, rozhoduje {@see CreditNoteContent}.
 *
 * Řádek slevy (#2563) klesá ve stejném poměru jako cena, ze které se odečetl ({@see self::settled()}).
 *
 * Řečená částka je to, co zákazník dostane, tedy s DPH i u faktury s cenami bez DPH (zakladatel 31. 12. 2026); cenu
 * položky k ní dopočítá {@see self::forSaid()}. U cen bez DPH některou částku s DPH žádný základ nedá (DPH se zaokrouhluje
 * ze součtu skupiny). Chybějící haléř pak nese DPH dobropisu a stav si ho pamatuje (`$vatDrift`: o kolik se DPH zbytku
 * faktury liší od vzorce), takže další dobropisy na něj navážou a s poslední vrácenou položkou skupiny se srovná.
 *
 * @phpstan-type LineState array{quantity: numeric-string, lumps: int}
 * @phpstan-type InvoiceLine array{id: string, name: string, quantity: numeric-string, unit: string, unit_price: int, vat_code: string|null, vat_mode: string, vat_rate_bp: int, origin: string, price_list_item_id: string|null, line_key: int|null, discounted_line_key: int|null, discount_no: int|null, discount_given: int|null, discount_share: string|null}
 * @phpstan-type Credit array{numeric-string, string, int}
 */
final readonly class RemainingInvoice
{
    /**
     * @param  array<int, InvoiceLine>  $lines  řádky faktury podle pořadí
     * @param  list<LineItem>  $items  řádky faktury a jejích vystavených dobropisů pro součty
     * @param  array<int, LineState>  $state  zbylé množství a součet oprav částkou podle pořadí řádku
     * @param  array<string, int>  $drift
     */
    private function __construct(public array $lines, public array $items, private PriceBasis $basis, private array $state, private array $drift) {}

    /** @throws Rejection když se částka nevejde do `bigint` */
    public static function of(Document $invoice): self
    {
        /** @var array<int, InvoiceLine> $lines */
        $lines = DB::table('document_lines')->where('document_id', $invoice->id)->orderBy('position')
            ->get(['id', 'position', 'name', 'quantity', 'unit', 'unit_price', 'vat_code', 'vat_mode', 'vat_rate_bp', 'origin', 'price_list_item_id', 'line_key', 'discounted_line_key', 'discount_no', 'discount_given', 'discount_share'])
            ->keyBy('position')->map(fn (object $line) => (array) $line)->all();
        $items = array_map(fn (array $line) => self::item($line, $line['quantity'], $line['unit_price']), array_values($lines));
        $state = array_map(fn (array $line) => ['quantity' => $line['quantity'], 'lumps' => 0], $lines);
        $positions = array_flip(array_column($lines, 'id', 'position'));
        $remaining = new self($lines, $items, PriceBases::registered()->get((string) $invoice->price_basis), $state, []);
        foreach (InvoiceCredits::lines($invoice) as $credited) {
            $position = $positions[$credited['corrected_line_id']] ?? throw new LogicException('Položka dobropisu neodkazuje na položku faktury.');
            [$items[], $remaining] = $remaining->credited($position, [$credited['quantity'], $credited['unit'], $credited['unit_price']]);
        }
        $drift = array_map(fn (int $vat, string $group): int => ExactAmount::subtract($vat, $remaining->row($group)->vat), $sealed = InvoiceCredits::remainingVat($invoice), array_keys($sealed));

        return new self($lines, $items, $remaining->basis, $remaining->state, array_combine(array_keys($sealed), $drift));
    }

    public function isDiscount(int $position): bool
    {
        return $this->lines[$position]['origin'] === QuoteLine::DISCOUNT;
    }

    /** Je v ceně položky odečtená sleva? */
    public function discounts(int $position): bool
    {
        return array_any(array_keys($this->lines), fn (int $at): bool => $this->isDiscount($at) && in_array($position, $this->priced($at), true));
    }

    /**
     * Řádky, ze kterých se odečetl řádek slevy `$discount`: řádky faktury před ním ve stejné skupině rekapitulace, u slevy
     * na položku jen řádky té položky a jejích slev a u dílu slevy bez DPH jen řádky toho dílu, jak je skládá {@see DiscountLines}.
     *
     * @return array<int> pořadí řádků
     */
    private function priced(int $discount): array
    {
        ['discounted_line_key' => $key, 'discount_share' => $share] = $this->lines[$discount];

        return array_filter(array_keys($this->lines), fn (int $at): bool => $at < $discount && $this->group($at) === $this->group($discount)
            && ($key === null || $key === ($this->lines[$at]['line_key'] ?? $this->lines[$at]['discounted_line_key']))
            && ($share === null || $share === $this->lines[$at]['discount_share']));
    }

    /** @return numeric-string */
    public function quantity(int $position): string
    {
        return $this->state[$position]['quantity'];
    }

    /**
     * Částka řádku: zbylé množství za jeho cenu plus opravy částkou, v základu cen faktury.
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public function amount(int $position): int
    {
        ['quantity' => $quantity, 'lumps' => $lumps] = $this->state[$position];

        return ExactAmount::sum([self::item($this->lines[$position], $quantity, $this->lines[$position]['unit_price'])->amount(), $lumps]);
    }

    /**
     * Oprava řádku faktury a stav po ní. Oprava množstvím (v jednotce a ceně řádku) má částku jako rozdíl částky zbylého
     * množství po opravě a před ní; oprava částkou je paušál a sčítá se zvlášť.
     *
     * @param  Credit  $credit  `[množství, jednotka, cena]` řádku dobropisu
     * @return array{LineItem, self}
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public function credited(int $position, array $credit): array
    {
        [$quantity, $unit, $unitPrice] = $credit;
        $original = $this->lines[$position];
        $state = $this->state[$position];
        if ($unit !== $original['unit'] || $unitPrice !== $original['unit_price']) {
            $item = self::item($original, $quantity, $unitPrice);

            return [$item, $this->with($position, $state['quantity'], ExactAmount::sum([$state['lumps'], $item->amount()]))];
        }
        $after = bcadd($state['quantity'], $quantity, 3);
        $difference = ExactAmount::subtract(self::item($original, $after, $unitPrice)->amount(), self::item($original, $state['quantity'], $unitPrice)->amount());

        return [self::item($original, $quantity, $unitPrice, $difference), $this->with($position, $after, $state['lumps'])];
    }

    /**
     * Opravy řádků slev k opravám položek: o kolik se řádek slevy liší od svého dílu ze zbylé ceny ({@see self::settled()}).
     *
     * @return array<int, array{LineItem, Credit}> položka výpočtu a sloupce řádku dobropisu podle pořadí řádku slevy
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public function discountShares(): array
    {
        $settled = $this->settled();
        $shares = [];
        foreach (array_filter(array_keys($this->lines), $this->isDiscount(...)) as $position) {
            $share = ExactAmount::subtract($this->amount($position), $settled->amount($position));
            if ($share !== 0) {
                $credit = ['-1.000', Unit::LumpSum->value, $share];
                $shares[$position] = [$this->credited($position, $credit)[0], $credit];
            }
        }

        return $shares;
    }

    /**
     * Kolik z každé slevy nabídky (podle pořadí od 1) a z kterého dílu (`''` = nedělená) řádky slev po
     * vystavených dobropisech ještě dávají: s vrácenou částí řádku klesne ve stejném poměru i to, co řádek ze slevy dal.
     *
     * @return array<int, array<string, int>>
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public function discountsGiven(): array
    {
        $given = [];
        foreach ($this->lines as $position => $line) {
            if ($line['discount_no'] !== null) {
                $part = ExactAmount::mulDiv((int) $line['discount_given'], -$this->amount($position), -$this->original($position));
                $given[$line['discount_no']][$line['discount_share'] ?? ''] = ExactAmount::sum([$given[$line['discount_no']][$line['discount_share'] ?? ''] ?? 0, $part]);
            }
        }

        return $given;
    }

    /**
     * Kolik jde za položku nejvýš vrátit řečenou částkou: její cena po slevě a dřívějších dobropisech, s DPH, nebo bez.
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public function returnable(int $position, bool $withoutVat = false): int
    {
        $group = $this->group($position);
        $empty = $this->reduced($position, $this->amount($position));
        $drift = $withoutVat || $empty->vatDrift($group) !== 0 ? 0 : $this->vatDrift($group);

        return ExactAmount::sum([$this->returned($position, $this->amount($position), $withoutVat), $drift]);
    }

    /**
     * Cena položky v základu cen faktury a před slevou, se kterou zákazník dostane zpět přesně `$said` haléřů, a stav s
     * haléřem DPH, který k tomu případně chybí. Bere se největší taková cena, aby s poslední vrácenou částkou nezbylo ani
     * z ceny před slevou nic.
     *
     * @param  int  $said  aspoň 1 a nejvýš {@see self::returnable()}
     * @return array{int, self}
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public function forSaid(int $position, int $said, bool $withoutVat): array
    {
        $most = $this->amount($position);
        if ($said === $this->returnable($position, $withoutVat)) {
            return [$most, $this];
        }
        $group = $this->group($position);
        $drift = $withoutVat ? 0 : $this->drift[$group] ?? 0;
        $least = 0;
        while ($least < $most) {
            $middle = intdiv($least + $most + 1, 2);
            if ($this->returned($position, $middle, $withoutVat) <= $said - $drift) {
                $least = $middle;
            } else {
                $most = $middle - 1;
            }
        }
        // Haléř, který sám o sobě DPH posune o další: vrátí se z ceny a DPH zůstane.
        $price = max(1, $least);
        if ($withoutVat) {
            return [$price, $this];
        }
        $left = ExactAmount::sum([$drift, $this->returned($position, $price, false), -$said]);

        return [$price, new self($this->lines, $this->items, $this->basis, $this->state, [...$this->drift, $group => $left])];
    }

    /**
     * O kolik haléřů se DPH zbytku faktury liší od vzorce, podle skupiny rekapitulace ({@see DocumentTotals::correction()}).
     *
     * @return array<string, int>
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public function vatDrifts(): array
    {
        $groups = array_keys($this->drift);

        return array_combine($groups, array_map($this->vatDrift(...), $groups));
    }

    /**
     * Skupina, ze které nic nezbývá, nese přesně nulu.
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private function vatDrift(string $group): int
    {
        return $this->sum($group) === 0 ? 0 : $this->drift[$group] ?? 0;
    }

    /** Skupina rekapitulace řádku ve tvaru klíče {@see DocumentTotals}: režim, kód a sazba DPH. */
    private function group(int $position): string
    {
        $line = $this->lines[$position];

        return DocumentTotals::group($line['vat_mode'], $line['vat_code'], $line['vat_rate_bp']);
    }

    /**
     * Stav, ve kterém z položky zbývá o `$price` haléřů méně.
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private function reduced(int $position, int $price): self
    {
        return $this->with($position, $this->state[$position]['quantity'], ExactAmount::subtract($this->state[$position]['lumps'], $price));
    }

    /**
     * Kolik se po slevách vrátí, když se z položky vrátí `$price` haléřů její ceny; s cenou neklesá.
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private function returned(int $position, int $price, bool $withoutVat): int
    {
        $group = $this->group($position);
        $before = $this->row($group);
        $after = $this->reduced($position, $price)->row($group);

        return $withoutVat ? ExactAmount::subtract($before->base, $after->base) : ExactAmount::subtract($before->total, $after->total);
    }

    /**
     * Řádek rekapitulace zbytku skupiny podle vzorce, se slevami v poměru ke zbytku.
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private function row(string $group): RecapRow
    {
        $line = $this->lines[array_find_key($this->lines, fn (array $line, int $position): bool => $this->group($position) === $group) ?? throw new LogicException('Faktura skupinu rekapitulace nemá.')];

        return RecapRow::of($line['vat_mode'], $line['vat_code'], $line['vat_rate_bp'], $this->sum($group), $this->basis);
    }

    /**
     * Součet zbytku řádků skupiny, se slevami v poměru k němu.
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private function sum(string $group): int
    {
        $settled = $this->settled();

        return $settled->total(array_filter(array_keys($this->lines), fn (int $position): bool => $this->group($position) === $group));
    }

    /**
     * @param  array<int>  $positions
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private function total(array $positions): int
    {
        return ExactAmount::sum(array_values(array_map($this->amount(...), $positions)));
    }

    /**
     * Stav, ve kterém má každý řádek slevy svůj díl ze zbylé ceny: klesne ve stejném poměru jako cena, ze které se odečetl
     * ({@see self::priced()}). Poměr se bere z celé faktury, ne z posledního dobropisu, takže na pořadí ani počtu
     * dobropisů nezáleží a s poslední vrácenou položkou je sleva přesně na nule.
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private function settled(): self
    {
        $settled = $this;
        foreach (array_filter(array_keys($this->lines), $this->isDiscount(...)) as $position) {
            $priced = $this->priced($position);
            $whole = ExactAmount::sum(array_values(array_map($this->original(...), $priced)));
            $share = ExactAmount::mulDiv($this->original($position), $settled->total($priced), $whole);
            $settled = $settled->reduced($position, ExactAmount::subtract($settled->amount($position), $share));
        }

        return $settled;
    }

    /**
     * Částka řádku na faktuře před dobropisy.
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private function original(int $position): int
    {
        return self::item($this->lines[$position], $this->lines[$position]['quantity'], $this->lines[$position]['unit_price'])->amount();
    }

    /** @param  numeric-string  $quantity */
    private function with(int $position, string $quantity, int $lumps): self
    {
        $state = $this->state;
        $state[$position] = ['quantity' => $quantity, 'lumps' => $lumps];

        return new self($this->lines, $this->items, $this->basis, $state, $this->drift);
    }

    /** @param  InvoiceLine  $line */
    private static function item(array $line, string $quantity, int $unitPrice, ?int $differenceAmount = null): LineItem
    {
        return new LineItem($quantity, $unitPrice, $line['vat_mode'], $line['vat_code'], $differenceAmount);
    }
}

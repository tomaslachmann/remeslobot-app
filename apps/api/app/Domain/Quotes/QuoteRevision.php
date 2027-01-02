<?php

namespace App\Domain\Quotes;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Units\Unit;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ValueError;

/**
 * Verze nabídky: kompletní snapshot obsahu, součtů a sazeb. Odeslanou verzi a její položky zamyká
 * i databáze (ADR 0006); koncept (`sent_at is null`) je nejvýš jeden na nabídku.
 *
 * @property string $id
 * @property string $company_id
 * @property string $quote_id
 * @property int $revision_no
 * @property string $price_basis
 * @property string $currency
 * @property string $taxable_date
 * @property string|null $valid_until
 * @property string $payment_method
 * @property array<string, mixed> $totals
 * @property list<array<string, mixed>> $discounts slevy, jak je řemeslník řekl ({@see AppliedDiscount::data()})
 * @property Carbon|null $sent_at
 */
final class QuoteRevision extends Model
{
    use BelongsToCompany, HasUuids;

    /** Kód odmítnutí: klíče řádků položek nesedí s nabídkou. */
    public const string LINE_KEYS = 'quote_line_keys';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['revision_no' => 'integer', 'totals' => 'array', 'discounts' => 'array', 'sent_at' => 'immutable_datetime'];
    }

    /**
     * Zapíše obsah do konceptu `$current`, nebo do nové verze, když `$current` chybí nebo už odešel. Položkám bez klíče
     * řádku přidělí další číslo nabídky (`quotes.last_line_key`); klíče, které položky nesou, ověří
     * ({@see self::lastKey()}). Řádky slev dopočítá
     * z toho, co řemeslník řekl ({@see QuoteContent::priced()}), a slevy uloží s verzí; obsah, který slevy neurčuje,
     * nechá slevy verze `$current`, takže po úpravě položek koruny zůstanou a procenta se přepočtou.
     * Volající drží zámek kořene agregátu ({@see Quote::forChange()}).
     *
     * @throws Rejection
     */
    public static function write(Quote $quote, QuoteContent $content, ?self $current = null): self
    {
        [$lines, $totals, $discounts] = ($content->discounts === null ? $content->withDiscounts($current?->discounts() ?? []) : $content)->priced();
        $lastKey = self::lastKey($quote, $current === null, $lines);
        $revision = $current;
        if ($revision === null || $revision->sent_at !== null) {
            $revision = new self(['quote_id' => $quote->id, 'revision_no' => ($current->revision_no ?? 0) + 1]);
        } else {
            DB::table('quote_lines')->where('revision_id', $revision->id)->delete();
        }
        $revision->fill([
            'price_basis' => $content->priceBasis,
            'currency' => 'CZK',
            'taxable_date' => $content->taxableDate,
            'valid_until' => $content->validUntil,
            'payment_method' => $content->paymentMethod->value,
            'totals' => $totals->toArray(),
            'discounts' => array_map(fn (AppliedDiscount $discount): array => $discount->data(), array_values($discounts)),
        ])->save();

        // Pořadí řádků je pořadí výpočtu: sazba řádku je na stejném indexu v součtech. Nová položka dostane další klíč
        // řádku nabídky; číslo se nevrací, ani když položka zmizí. Řádek slevy klíč nemá; nese pořadí slevy mezi uloženými.
        $numbers = array_flip(array_keys($discounts));
        foreach ($lines as $position => $line) {
            $key = $line->origin === QuoteLine::DISCOUNT ? null : $line->key ?? ++$lastKey;
            DB::table('quote_lines')->insert([
                'id' => (string) Str::uuid7(),
                'company_id' => $quote->company_id,
                'revision_id' => $revision->id,
                'position' => $position + 1,
                'line_key' => $key,
                'name' => $line->name,
                'quantity' => $line->quantity,
                'unit' => $line->unit->value,
                'unit_price' => $line->unitPrice,
                'currency' => 'CZK',
                'vat_code' => $line->vatCode,
                'vat_mode' => $line->vatMode,
                'vat_rate_bp' => $totals->lines[$position]['vat_rate_bp'],
                'origin' => $line->origin,
                'price_list_item_id' => $line->priceListItemId,
                'vat_estimated' => $line->vatEstimated,
                'discount_no' => $line->discountNo === null ? null : $numbers[$line->discountNo - 1] + 1,
                'discount_given' => $line->discountGiven,
            ]);
        }
        if ($lastKey !== ($quote->last_line_key ?? 0)) {
            $quote->last_line_key = $lastKey;
            $quote->save();
        }

        return $revision;
    }

    /**
     * Poslední přidělený klíč řádku nabídky po ověření klíčů, které položky nesou: každý nejvýš jednou a jen klíč
     * položky některé verze téže nabídky (poslední, nebo odeslané, ze které se počítá sleva). Klíč položky, kterou už
     * žádná verze nemá, se nevrací. První verze nové nabídky smí položky očíslovat sama. Volá se před přepsáním
     * řádků neodeslané verze.
     *
     * @param  list<QuoteLine>  $lines
     *
     * @throws Rejection když klíč žádná verze nabídky nemá nebo ho nesou dvě položky
     */
    private static function lastKey(Quote $quote, bool $first, array $lines): int
    {
        $given = array_values(array_filter(array_map(fn (QuoteLine $line): ?int => $line->key, $lines), is_int(...)));
        $known = $first ? $given : DB::table('quote_lines')->whereIn('revision_id', self::query()->where('quote_id', $quote->id)->select('id'))->whereNotNull('line_key')->distinct()->pluck('line_key')->all();
        if (count($given) !== count(array_unique($given)) || array_any($given, fn (int $key): bool => $key < 1 || ! in_array($key, $known, true))) {
            throw QuoteNotSaved::because(self::LINE_KEYS, 'Klíče řádků položek nesedí s nabídkou: každý smí být jen jednou a jen klíč položky, kterou nabídka má.');
        }

        return $first ? max([0, ...$given]) : $quote->last_line_key ?? 0;
    }

    /**
     * Slevy verze, jak je řemeslník řekl; co z uloženého nejde přečíst, mezi nimi není.
     *
     * @return list<AppliedDiscount>
     */
    public function discounts(): array
    {
        return array_values(array_filter(array_map(AppliedDiscount::from(...), $this->discounts)));
    }

    /**
     * Položky verze bez řádků slev, v pořadí.
     *
     * @return list<array<string, mixed>>
     */
    public function items(): array
    {
        return array_values(array_filter($this->lines(), fn (array $row): bool => ($row['origin'] ?? null) !== QuoteLine::DISCOUNT));
    }

    /**
     * Obsah verze: položky, podmínky a slevy, jak je verze nese.
     *
     * @throws Rejection když verze nemá tvar, který jde přečíst
     */
    public function content(): QuoteContent
    {
        try {
            $lines = array_map(fn (array $row): QuoteLine => new QuoteLine(
                self::text($row, 'name'),
                self::text($row, 'quantity'),
                Unit::from(self::text($row, 'unit')),
                is_int($row['unit_price'] ?? null) ? $row['unit_price'] : throw new InvalidArgumentException('Cena položky nabídky není celé číslo.'),
                self::text($row, 'vat_mode'),
                is_string($row['vat_code'] ?? null) ? $row['vat_code'] : null,
                self::text($row, 'origin'),
                is_string($row['price_list_item_id'] ?? null) ? $row['price_list_item_id'] : null,
                ($row['vat_estimated'] ?? false) === true,
                is_int($row['line_key'] ?? null) ? $row['line_key'] : null,
            ), $this->items());
        } catch (InvalidArgumentException|ValueError) {
            throw new Rejection('invalid_quote_revision', 'Verzi nabídky nejde přečíst pro výpočet.');
        }

        return new QuoteContent($lines, $this->price_basis, $this->taxable_date, $this->valid_until, PaymentMethod::from($this->payment_method), $this->discounts());
    }

    /**
     * @param  array<string, mixed>  $row
     *
     * @throws InvalidArgumentException
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        return is_string($value) ? $value : throw new InvalidArgumentException("Sloupec {$column} položky nabídky není text.");
    }

    /** Poslední den platnosti verze; `null` = verze platnost nemá. */
    public function validUntil(): ?LocalDate
    {
        return $this->valid_until === null ? null : LocalDate::fromString($this->valid_until);
    }

    /**
     * Uplynula platnost verze ke dni `$today` (dnešek firmy v jejím pásmu)? Poslední den platnosti ještě
     * platí, verze bez platnosti neuplyne nikdy.
     */
    public function lapsedOn(LocalDate $today): bool
    {
        return self::isLapsed($this->validUntil(), $today);
    }

    /** Stav nabídky z pohledu zákazníka ke dni firmy; platnost mění jen stav čekající nabídky. */
    public static function customerState(string $state, ?LocalDate $validUntil, LocalDate $today): string
    {
        return $state === Quote::SENT && self::isLapsed($validUntil, $today) ? Quote::LAPSED : $state;
    }

    private static function isLapsed(?LocalDate $until, LocalDate $today): bool
    {
        return $until !== null && $until->compare($today) < 0;
    }

    /**
     * Částka k úhradě ze snímku verze, jak ji čte člověk, s větou o dani („8 470 Kč s DPH“); `null` = verze
     * částku nemá, nebo o dani nejde říct pravdivou větu ({@see SpokenAmount::payable()}). Sdílí ji parťák i portál.
     */
    public function spokenPayable(): ?string
    {
        return SpokenAmount::payable($this->totals, $this->currency);
    }

    /**
     * Číslo verze a částka k vyslovení pro Báru; bez částky ({@see self::spokenPayable()}) pole `payable` chybí.
     *
     * @return array{revision_no: int, payable?: string}
     */
    public function spokenFacts(): array
    {
        return ['revision_no' => $this->revision_no, ...SpokenAmount::payableField($this->totals, $this->currency)];
    }

    /** @return list<array<string, mixed>> */
    public function lines(): array
    {
        return self::linesOf([$this->id])[$this->id] ?? [];
    }

    /**
     * Položky verzí `$revisionIds` v pořadí položek jedním dotazem (stránka s víc nabídkami); verze bez položek
     * ve výsledku není.
     *
     * @param  list<string>  $revisionIds
     * @return array<string, list<array<string, mixed>>> podle ID verze
     */
    public static function linesOf(array $revisionIds): array
    {
        $lines = [];
        foreach (DB::table('quote_lines')->whereIn('revision_id', $revisionIds)->orderBy('position')->get() as $row) {
            /** @var array<string, mixed> $attributes Sloupce vrácené databází mají textové názvy. */
            $attributes = get_object_vars($row);
            if (is_string($attributes['revision_id'] ?? null)) {
                $lines[$attributes['revision_id']][] = $attributes;
            }
        }

        return $lines;
    }
}

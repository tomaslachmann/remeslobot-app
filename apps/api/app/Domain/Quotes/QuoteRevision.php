<?php

namespace App\Domain\Quotes;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Quotes\Content\QuoteContent;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
 * @property Carbon|null $sent_at
 */
final class QuoteRevision extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['revision_no' => 'integer', 'totals' => 'array', 'sent_at' => 'immutable_datetime'];
    }

    /**
     * Zapíše obsah do konceptu `$current`, nebo do nové verze, když `$current` chybí nebo už odešel.
     * Položka, kterou úprava nechala s cenou po slevě, si nechá i cenu před slevou, i když `$current` už odešel: podle ní
     * se pozná, že v ceně sleva je a z čeho se počítala.
     * Volající drží zámek kořene agregátu ({@see Quote::forChange()}).
     *
     * @throws Rejection
     */
    public static function write(Quote $quote, QuoteContent $content, ?self $current = null): self
    {
        $totals = $content->totals();
        $revision = $current;
        $beforeDiscount = [];
        foreach ($current?->lines() ?? [] as ['name' => $name, 'unit' => $unit, 'unit_price' => $price, 'price_before_discount' => $before]) {
            $beforeDiscount[json_encode([$name, $unit, $price], JSON_THROW_ON_ERROR)] = $before;
        }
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
        ])->save();

        // Pořadí položek je pořadí výpočtu: sazba položky je na stejném indexu v součtech. Index se počítá,
        // ne bere z klíčů pole, takže sedí i u pole, které za běhu není seznam.
        $position = 0;
        foreach ($content->lines as $line) {
            DB::table('quote_lines')->insert([
                'id' => (string) Str::uuid7(),
                'company_id' => $quote->company_id,
                'revision_id' => $revision->id,
                'position' => $position + 1,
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
                'price_before_discount' => $line->priceBeforeDiscount ?? $beforeDiscount[json_encode([$line->name, $line->unit->value, $line->unitPrice], JSON_THROW_ON_ERROR)] ?? null,
            ]);
            $position++;
        }

        return $revision;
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

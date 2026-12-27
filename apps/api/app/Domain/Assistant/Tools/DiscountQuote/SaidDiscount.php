<?php

namespace App\Domain\Assistant\Tools\DiscountQuote;

use App\Domain\Ai\ToolCall;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\Discounts;
use App\Domain\Quotes\Discount\Targets\DiscountTarget;
use App\Domain\Quotes\Discount\Targets\Item\QuoteItem;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Units\Money\MoneyInput;

/**
 * Sleva, jak ji řemeslník řekl a model poslal do `discount_quote` (#2444): kolik (procenta, nebo koruny, vždy právě
 * jedno), na co (celá nabídka, nebo položka odkazem na její řádek) a jestli ji ruší. Koruny z nabídky s DPH jsou z ceny
 * s DPH, bez DPH jen když to řekl výslovně (zakladatel 27. 12. 2026). Nic se tu nečte z jeho věty: všechno říká model
 * strukturovaně (ADR 0041). Texty pro model TODO(#746): bez evalu.
 */
final class SaidDiscount
{
    private const string PERCENT_DESCRIPTION = 'Kolik procent slevy řekl, jako číslo: deset procent → 10, sedm a půl procenta → 7.5. Když řekl slevu v korunách, null.';

    private const string AMOUNT_DESCRIPTION = 'O kolik korun má cena klesnout, když slevu řekl v korunách: pět stovek → 500. Když řekl procenta, null.';

    private const string VAT_DESCRIPTION = 'Jen u discount_amount: without_vat, jen když výslovně řekl, že je sleva bez DPH. Jinak null: sleva v korunách je z ceny s DPH, o tolik míň zákazník zaplatí.';

    private const string LINE_DESCRIPTION = 'null u slevy z celé nabídky. U slevy jen na jednu položku pořadí jejího řádku v nabídce, jak je v position u lines v záznamu nabídky; název položky sem nepiš.';

    private const string REMOVE_DESCRIPTION = 'true, jen když chce slevu zrušit: z celé nabídky (line null), nebo z položky (line); discount_percent i discount_amount pak pošli null. Jinak false.';

    public const string NO_PERCENT = DiscountQuoteTool::NOT_WRITTEN.'sleva je číslo od 0.01 do 100, nejvýš se dvěma desetinnými místy. Když nevíš, kolik procent řemeslník myslel, zeptej se ho.';

    public const string NO_AMOUNT = DiscountQuoteTool::NOT_WRITTEN.'sleva v korunách je částka větší než nula, nejvýš se dvěma desetinnými místy. Když nevíš, kolik korun řemeslník myslel, zeptej se ho.';

    public const string ONE_KIND = DiscountQuoteTool::NOT_WRITTEN.'pošli právě jedno: discount_percent, když řekl procenta, nebo discount_amount, když řekl koruny. Když nevíš, co z toho myslel, zeptej se ho.';

    public const string REMOVE_ALONE = DiscountQuoteTool::NOT_WRITTEN.'s remove true pošli discount_percent i discount_amount null. Když chce jinou slevu místo dosavadní, pošli jen tu novou s remove false.';

    /** Pořadí řádku. */
    public const string NO_LINE = DiscountQuoteTool::NOT_WRITTEN.'řádek %d nabídka nemá. Pořadí řádku položky vezmi z position u lines v záznamu nabídky (get_record).';

    /** Pořadí řádku a jeho název. */
    public const string LINE_IS_DISCOUNT = DiscountQuoteTool::NOT_WRITTEN.'řádek %d („%s“) je řádek slevy, ne položka. Pošli pořadí řádku položky, ke které sleva patří, nebo null u slevy z celé nabídky.';

    /** Druhy slevy v tomhle nástroji podle {@see Discount::field()}: pole vstupu, jeho popis a rada, když hodnota není v mezích. */
    private const array INPUTS = [
        'discount_bp' => ['name' => 'discount_percent', 'description' => self::PERCENT_DESCRIPTION, 'invalid' => self::NO_PERCENT],
        'discount_amount' => ['name' => 'discount_amount', 'description' => self::AMOUNT_DESCRIPTION.' '.MoneyInput::UNIT, 'invalid' => self::NO_AMOUNT],
    ];

    /** @return array<string, array<string, mixed>> pole schématu nástroje */
    public static function properties(): array
    {
        $properties = [];
        foreach (self::INPUTS as ['name' => $name, 'description' => $description]) {
            $properties[$name] = ['type' => ['number', 'null'], 'description' => $description];
        }

        return [
            ...$properties,
            'amount_vat' => ['type' => ['string', 'null'], 'enum' => [Discount::WITH_VAT, Discount::WITHOUT_VAT, null], 'description' => self::VAT_DESCRIPTION],
            'line' => ['type' => ['integer', 'null'], 'description' => self::LINE_DESCRIPTION],
            'remove' => ['type' => 'boolean', 'description' => self::REMOVE_DESCRIPTION],
        ];
    }

    /** Chce slevu zrušit? */
    public static function removes(ToolCall $call): bool
    {
        return ($call->input['remove'] ?? false) === true;
    }

    /**
     * Sleva z volání, u nabídky s DPH (`$taxed`) ve významu z `amount_vat`. Text = proč ji z volání přečíst nejde.
     * `null` = slevu ruší a žádnou neposlal.
     */
    public static function discount(ToolCall $call, bool $taxed): Discount|string|null
    {
        $given = array_filter(self::INPUTS, fn (array $kind): bool => isset($call->input[$kind['name']]));
        if (self::removes($call)) {
            return $given === [] ? null : self::REMOVE_ALONE;
        }
        if (count($given) !== 1) {
            return self::ONE_KIND;
        }
        $kind = reset($given);
        // Setiny procenta z procent jsou týž převod jako haléře z korun: číslo, jak ho řekl, nejvýš se dvěma desetinnými místy.
        $discount = Discounts::of([key($given) => MoneyInput::minorUnits($call->input[$kind['name']])]);
        if ($discount === null) {
            return $kind['invalid'];
        }
        $said = $call->input['amount_vat'] ?? null;

        return $discount->meanings()[$taxed && is_string($said) ? $said : Discount::WITH_VAT] ?? $discount;
    }

    /**
     * Na co sleva je: celá nabídka, nebo položka na řádku `line` verze `$shown`, kterou Bára v záznamu nabídky vidí.
     * Položku pak sleva drží názvem z té verze, ne z věty. Text = proč to z volání přečíst nejde.
     */
    public static function target(ToolCall $call, QuoteRevision $shown): DiscountTarget|string
    {
        $line = $call->input['line'] ?? null;
        if (! is_int($line)) {
            return new WholeQuote;
        }
        $row = $shown->lines()[$line - 1] ?? null;
        $name = $row['name'] ?? null;
        if ($line < 1 || ! is_string($name)) {
            return sprintf(self::NO_LINE, $line);
        }

        return ($row['origin'] ?? null) === QuoteLine::DISCOUNT ? sprintf(self::LINE_IS_DISCOUNT, $line, $name) : new QuoteItem($name);
    }
}

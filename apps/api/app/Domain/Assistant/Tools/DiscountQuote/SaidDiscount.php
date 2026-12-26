<?php

namespace App\Domain\Assistant\Tools\DiscountQuote;

use App\Domain\Ai\ToolCall;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Units\Money\MoneyInput;

/**
 * Sleva, jak ji řemeslník řekl a model poslal do `discount_quote`: procenta, nebo koruny (#2444), vždy právě jedno. U korun
 * z nabídky s DPH záleží na tom, jestli jsou s DPH, nebo bez; když to neřekl, kód to nehádá a vrátí oba významy.
 * Texty pro model TODO(#746): bez evalu.
 */
final class SaidDiscount
{
    /** Sleva v korunách je z ceny s DPH. */
    public const string WITH_VAT = 'with_vat';

    /** Sleva v korunách je z ceny bez DPH. */
    public const string WITHOUT_VAT = 'without_vat';

    private const string PERCENT_DESCRIPTION = 'Kolik procent slevy řekl, jako číslo: deset procent → 10, sedm a půl procenta → 7.5. Když řekl slevu v korunách, null.';

    private const string AMOUNT_DESCRIPTION = 'O kolik korun má cena klesnout, když slevu řekl v korunách: pět stovek → 500. Když řekl procenta, null.';

    private const string VAT_DESCRIPTION = 'Jen u discount_amount: with_vat, když řekl, že je sleva s DPH, without_vat, když řekl, že je bez DPH. Když to neřekl, null; nedomýšlej to, nástroj ti řekne, jestli se ho máš zeptat.';

    public const string NO_PERCENT = DiscountQuoteTool::NOT_WRITTEN.'sleva je číslo od 0.01 do 100, nejvýš se dvěma desetinnými místy. Když nevíš, kolik procent řemeslník myslel, zeptej se ho.';

    public const string NO_AMOUNT = DiscountQuoteTool::NOT_WRITTEN.'sleva v korunách je částka větší než nula, nejvýš se dvěma desetinnými místy. Když nevíš, kolik korun řemeslník myslel, zeptej se ho.';

    public const string ONE_KIND = DiscountQuoteTool::NOT_WRITTEN.'pošli právě jedno: discount_percent, když řekl procenta, nebo discount_amount, když řekl koruny. Když nevíš, co z toho myslel, zeptej se ho.';

    /** @return array<string, array<string, mixed>> pole schématu nástroje */
    public static function properties(): array
    {
        return [
            'discount_percent' => ['type' => ['number', 'null'], 'description' => self::PERCENT_DESCRIPTION],
            'discount_amount' => MoneyInput::schema(self::AMOUNT_DESCRIPTION, nullable: true),
            'amount_vat' => ['type' => ['string', 'null'], 'enum' => [self::WITH_VAT, self::WITHOUT_VAT, null], 'description' => self::VAT_DESCRIPTION],
        ];
    }

    /**
     * Slevy, které jeho slova mohou znamenat, podle `amount_vat`: dvě jen u korun z nabídky s DPH (`$hasVat`), u kterých
     * neřekl, jestli jsou s DPH. Text = proč z volání slevu přečíst nejde.
     *
     * @return non-empty-array<string, Discount>|string
     */
    public static function readings(ToolCall $call, bool $hasVat): array|string
    {
        $percent = $call->input['discount_percent'] ?? null;
        $amount = $call->input['discount_amount'] ?? null;
        if (($percent === null) === ($amount === null)) {
            return self::ONE_KIND;
        }
        if ($amount === null) {
            // Setiny procenta z procent jsou týž převod jako haléře z korun: číslo, jak ho řekl, nejvýš se dvěma desetinnými místy.
            $discount = PercentDiscount::from(MoneyInput::minorUnits($percent) ?? 0);

            return $discount === null ? self::NO_PERCENT : [self::WITH_VAT => $discount];
        }
        $hellers = MoneyInput::minorUnits($amount) ?? 0;
        if ($hellers < 1) {
            return self::NO_AMOUNT;
        }
        $readings = [self::WITH_VAT => new AmountDiscount($hellers), self::WITHOUT_VAT => new AmountDiscount($hellers, beforeVat: true)];
        $said = $hasVat ? $call->input['amount_vat'] ?? null : self::WITH_VAT;

        return is_string($said) && isset($readings[$said]) ? [$said => $readings[$said]] : $readings;
    }
}

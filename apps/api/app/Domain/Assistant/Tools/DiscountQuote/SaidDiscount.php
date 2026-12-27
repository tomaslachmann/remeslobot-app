<?php

namespace App\Domain\Assistant\Tools\DiscountQuote;

use App\Domain\Ai\ToolCall;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\Discounts;
use App\Domain\Units\Money\MoneyInput;

/**
 * Sleva, jak ji řemeslník řekl a model poslal do `discount_quote`: procenta, nebo koruny (#2444), vždy právě jedno. U korun
 * z nabídky s DPH záleží na tom, jestli jsou s DPH, nebo bez; když to neřekl, kód to nehádá a vrátí oba významy.
 * Texty pro model TODO(#746): bez evalu.
 */
final class SaidDiscount
{
    private const string PERCENT_DESCRIPTION = 'Kolik procent slevy řekl, jako číslo: deset procent → 10, sedm a půl procenta → 7.5. Když řekl slevu v korunách, null.';

    private const string AMOUNT_DESCRIPTION = 'O kolik korun má cena klesnout, když slevu řekl v korunách: pět stovek → 500. Když řekl procenta, null.';

    private const string VAT_DESCRIPTION = 'Jen u discount_amount: with_vat, když řekl, že je sleva s DPH, without_vat, když řekl, že je bez DPH. Když to neřekl, null; nedomýšlej to, nástroj ti řekne, jestli se ho máš zeptat.';

    public const string NO_PERCENT = DiscountQuoteTool::NOT_WRITTEN.'sleva je číslo od 0.01 do 100, nejvýš se dvěma desetinnými místy. Když nevíš, kolik procent řemeslník myslel, zeptej se ho.';

    public const string NO_AMOUNT = DiscountQuoteTool::NOT_WRITTEN.'sleva v korunách je částka větší než nula, nejvýš se dvěma desetinnými místy. Když nevíš, kolik korun řemeslník myslel, zeptej se ho.';

    public const string ONE_KIND = DiscountQuoteTool::NOT_WRITTEN.'pošli právě jedno: discount_percent, když řekl procenta, nebo discount_amount, když řekl koruny. Když nevíš, co z toho myslel, zeptej se ho.';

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

        return [...$properties, 'amount_vat' => ['type' => ['string', 'null'], 'enum' => [Discount::WITH_VAT, Discount::WITHOUT_VAT, null], 'description' => self::VAT_DESCRIPTION]];
    }

    /**
     * Slevy, které jeho slova mohou znamenat ({@see Discount::meanings()}), podle `amount_vat`: víc jen u nabídky s DPH
     * (`$hasVat`), u které neřekl, jestli je částka s DPH. Text = proč z volání slevu přečíst nejde.
     *
     * @return non-empty-array<string, Discount>|string
     */
    public static function readings(ToolCall $call, bool $hasVat): array|string
    {
        $given = array_filter(self::INPUTS, fn (array $kind): bool => isset($call->input[$kind['name']]));
        if (count($given) !== 1) {
            return self::ONE_KIND;
        }
        $kind = reset($given);
        // Setiny procenta z procent jsou týž převod jako haléře z korun: číslo, jak ho řekl, nejvýš se dvěma desetinnými místy.
        $discount = Discounts::of([key($given) => MoneyInput::minorUnits($call->input[$kind['name']])]);
        if ($discount === null) {
            return $kind['invalid'];
        }
        $meanings = $discount->meanings();
        $said = $hasVat ? $call->input['amount_vat'] ?? null : Discount::WITH_VAT;

        return is_string($said) && isset($meanings[$said]) ? [$said => $meanings[$said]] : $meanings;
    }
}

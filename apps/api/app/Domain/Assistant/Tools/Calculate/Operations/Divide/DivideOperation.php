<?php

namespace App\Domain\Assistant\Tools\Calculate\Operations\Divide;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\Calculate\Operations\CalculationOperation;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\LineItem;
use InvalidArgumentException;

/**
 * Podíl: částka děleno desetinným číslem, výsledek v haléřích half-up od nuly jako částka položky ({@see ExactAmount::mulDiv()}).
 * Dělitel má stejný tvar jako množství položky ({@see LineItem}), takže se počítá v tisícinách a celočíselně, bez floatů.
 */
final readonly class DivideOperation implements CalculationOperation
{
    public function name(): string
    {
        return 'divide';
    }

    public function description(): string
    {
        return 'divide: podíl, jedna částka v amounts (celek) děleno množstvím v quantity';
    }

    public function calculate(array $amounts, ?string $quantity): int
    {
        if (count($amounts) !== 1 || $quantity === null) {
            throw new Rejection('invalid_calculation', 'Podíl chce přesně jednu částku v amounts (celek) a dělitele v quantity.');
        }

        try {
            // Stejná kontrola tvaru jako u množství položky; částka se tu nepoužije.
            new LineItem($quantity, 0, 'non_payer');
        } catch (InvalidArgumentException) {
            throw new Rejection('invalid_calculation', 'Dělitel v quantity musí být desetinné číslo s tečkou, nejvýš na tři desetinná místa, třeba "2.5".');
        }
        /** @var numeric-string $quantity tvar hlídá LineItem */
        $thousandths = (int) bcmul($quantity, '1000', 0);
        if ($thousandths === 0) {
            throw new Rejection('invalid_calculation', 'Nulou dělit nejde, nic se nespočítalo.');
        }

        // Záporný dělitel mění znaménko čitatele, jmenovatel musí být kladný.
        return ExactAmount::mulDiv($amounts[0], $thousandths < 0 ? -1000 : 1000, abs($thousandths));
    }
}

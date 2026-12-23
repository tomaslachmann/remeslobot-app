<?php

namespace App\Domain\Drawer\Records;

use Closure;

/**
 * Hodnota jen pro aplikaci, která se spočítá teprve, když si ji aplikace rozbalí ({@see AppOnly::unwrap()}): pohled pro
 * model ji zahodí a nic se nečte (peníze zakázek v řádku, #1526). Výpočet se volá v kontextu firmy, ve kterém řádek vznikl.
 */
final readonly class Deferred
{
    /** @param  Closure(): mixed  $compute */
    public function __construct(private Closure $compute) {}

    public function value(): mixed
    {
        return ($this->compute)();
    }
}

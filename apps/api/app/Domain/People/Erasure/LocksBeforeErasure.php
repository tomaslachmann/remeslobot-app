<?php

namespace App\Domain\People\Erasure;

use App\Domain\Actions\ActionContext;
use App\Domain\People\Actions\ErasePerson;

/**
 * Krok výmazu ({@see ErasureStep}), jehož zámky musí jít před zámky ostatních kroků. {@see ErasePerson} se ho zeptá hned
 * po zámcích lidí, před prvním krokem, takže tyhle zámky na pořadí kroků v registru nezávisí. Zámky, které krok bere
 * až v {@see ErasureStep::erase()}, na něm závisí dál.
 *
 * Potřebují to místnosti: převzetí zprávy k odeslání drží místnost a čeká na řádek zprávy. Krok nabídek zařazenou zprávu
 * s odkazem stahuje; kdyby výmaz držel její řádek a teprve pak čekal na místnost, zamkli by se navzájem.
 */
interface LocksBeforeErasure
{
    /** @param  non-empty-list<string>  $personIds  jako u {@see ErasureStep::erase()} */
    public function lock(ActionContext $context, array $personIds): void;
}

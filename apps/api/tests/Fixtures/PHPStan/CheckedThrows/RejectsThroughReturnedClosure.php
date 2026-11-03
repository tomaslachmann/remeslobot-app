<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;
use Closure;
use Illuminate\Support\Collection;

/** Chyba: closure s odmítnutím, kterou vrátí metoda, předaná kolekci. */
final class RejectsThroughReturnedClosure
{
    /** @param  Collection<int, string>  $items */
    public function check(Collection $items): void
    {
        $items->each($this->rejecting());
    }

    /** @return Closure(): never */
    private function rejecting(): Closure
    {
        return function (): never {
            throw new Rejection('closed', 'Zavřeno.');
        };
    }
}

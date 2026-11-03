<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;
use Illuminate\Support\Collection;

/** Chyba: first-class callable metody i statické metody s odmítnutím předaný kolekci. */
final class RejectsThroughFirstClassCallable
{
    /** @param  Collection<int, string>  $items */
    public function check(Collection $items): void
    {
        $items->each($this->reject(...));
        $items->each(self::rejectStatic(...));
    }

    /** @throws Rejection */
    public function reject(): void
    {
        throw new Rejection('closed', 'Zavřeno.');
    }

    /** @throws Rejection */
    public static function rejectStatic(): void
    {
        throw new Rejection('closed', 'Zavřeno.');
    }
}

<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;
use Illuminate\Support\Facades\DB;

/** Chyba: closure s odmítnutím ve fasádě `DB::transaction` (s Larastanem i bez něj). */
final class RejectsThroughFacade
{
    public function check(): void
    {
        DB::transaction(function (): void {
            throw new Rejection('closed', 'Zavřeno.');
        });
    }
}

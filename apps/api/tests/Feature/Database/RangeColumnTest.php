<?php

use App\Support\Database\RangeColumn;
use Illuminate\Support\Facades\DB;

it('nepodporovaný typ intervalu odmítne před odesláním SQL', function () {
    DB::enableQueryLog();
    DB::flushQueryLog();

    expect(fn () => RangeColumn::bounded('busy_times', 'during', 'int4range'))
        ->toThrow(InvalidArgumentException::class)
        ->and(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
});

<?php

namespace App\Domain\Jobs\PersonErasure;

use App\Domain\Actions\InvocationPeriod;

/** Zakázky, které v období `$period` patřily vymazávanému člověku ({@see JobTenures}). */
final readonly class JobTenure
{
    /** @param  list<string>  $jobIds */
    public function __construct(public array $jobIds, public InvocationPeriod $period) {}
}

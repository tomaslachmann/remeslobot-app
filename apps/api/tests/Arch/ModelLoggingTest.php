<?php

use Illuminate\Support\Facades\Log;

/*
 * Rozbitý log nesmí zaplacené volání změnit na selhání ani ztratit jeho útratu (#233): kód volání
 * modelu píše do logu přes `SafeLog`.
 */

arch('vnitřek portu modelu nepíše do logu přímo')
    ->expect('App\Domain\Ai\Internal')
    ->not->toUse([Log::class, 'report', 'logger', 'info']);

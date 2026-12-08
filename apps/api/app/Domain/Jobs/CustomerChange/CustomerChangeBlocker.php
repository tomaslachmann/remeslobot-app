<?php

namespace App\Domain\Jobs\CustomerChange;

use App\Domain\Jobs\Actions\ChangeJobCustomer;

/**
 * Vazba zakázky, se kterou by změna zákazníka dala nesmysl ({@see ChangeJobCustomer}).
 * Každý druh vazby je modul, který se zaregistruje tagem `JobsServiceProvider::CUSTOMER_CHANGE_BLOCKERS`;
 * akce se podle druhu nevětví.
 */
interface CustomerChangeBlocker
{
    /** Stálý kód důvodu, jak ho vrací odmítnutí v `blockers`. */
    public function code(): string;

    /** Drží zakázka vazbu, kvůli které se zákazník měnit nesmí? Čte ve firmě z `CompanyContext::run()` volajícího. */
    public function blocks(string $jobId): bool;
}

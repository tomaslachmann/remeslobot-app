<?php

namespace App\Domain\Users\Names;

use App\Domain\Company\Events\MemberAccepted;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Users\Gender\AccountGenderTrigger;

/**
 * Účet vstoupil do firmy: pády jména navrhne job mimo zápis členství (#1060). Stejný vstup jako
 * u rodu účtu ({@see AccountGenderTrigger}), vlastník vstupuje také přes
 * `MemberAccepted`. Volání modelu nepatří do transakce konzumenta, job jde do fronty v ní.
 */
final readonly class AccountNameFormsTrigger implements Consumer
{
    public function name(): string
    {
        return 'users.account_name_forms';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $userId = $event->payload['user_id'] ?? null;
        if ($event->is(MemberAccepted::class) && is_string($userId)) {
            dispatch(new FillAccountNameForms($event->companyId, $userId));
        }
    }
}

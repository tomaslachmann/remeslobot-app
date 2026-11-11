<?php

namespace App\Domain\Users\Gender;

use App\Domain\Company\Events\MemberAccepted;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Users\SignIn\SignIn;

/**
 * Účet vstoupil do firmy: rod doplní job mimo zápis členství (#992). Vlastník, který firmu zakládá,
 * vstupuje stejně: registrace mu členství přijme ({@see SignIn}), takže
 * `company.created` vlastní spouštěč nepotřebuje a model se kvůli jednomu vstupu nevolá dvakrát.
 * Volání modelu nepatří do transakce konzumenta, job jde do fronty v ní (jako u tvarů jména zákazníka).
 */
final readonly class AccountGenderTrigger implements Consumer
{
    public function name(): string
    {
        return 'users.account_gender';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $userId = $event->payload['user_id'] ?? null;
        if ($event->is(MemberAccepted::class) && is_string($userId)) {
            dispatch(new FillAccountGender($event->companyId, $userId));
        }
    }
}

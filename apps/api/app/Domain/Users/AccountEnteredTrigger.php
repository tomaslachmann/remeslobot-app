<?php

namespace App\Domain\Users;

use App\Domain\Company\Events\MemberAccepted;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Domain\Users\SignIn\SignIn;

/**
 * Účet vstoupil do firmy: rod (#992) a pády jména (#1060) doplní joby mimo zápis členství. Vlastník,
 * který firmu zakládá, vstupuje stejně: registrace mu členství přijme ({@see SignIn}), takže
 * `company.created` vlastní spouštěč nepotřebuje a model se kvůli jednomu vstupu nevolá dvakrát.
 * Volání modelu nepatří do transakce konzumenta, joby jdou do fronty v ní. Další doplnění po vstupu
 * se přidá sem, jedním řádkem v {@see self::JOBS}.
 */
final readonly class AccountEnteredTrigger implements Consumer
{
    /** @var list<class-string<FillAccountGender|FillAccountNameForms>> */
    private const array JOBS = [FillAccountGender::class, FillAccountNameForms::class];

    public function name(): string
    {
        return 'users.account_entered';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $userId = $event->payload['user_id'] ?? null;
        if (! $event->is(MemberAccepted::class) || ! is_string($userId)) {
            return;
        }
        foreach (self::JOBS as $job) {
            dispatch(new $job($event->companyId, $userId));
        }
    }
}

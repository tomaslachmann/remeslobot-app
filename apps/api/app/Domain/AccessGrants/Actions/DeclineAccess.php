<?php

namespace App\Domain\AccessGrants\Actions;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;

/**
 * „Teď ne“ na nabídku přístupu (#77): stav `declined` a odložení o {@see AccessGrants::SNOOZE_DAYS} dní,
 * po které se parťák na týž přístup neptá. Udělený přístup se nevypíná odmítnutím, ale odebráním.
 */
final readonly class DeclineAccess implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $kind) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $userId = AccessGrants::userOf($context);
        $kind = app(AccessKinds::class)->get($this->kind);
        $holder = $kind->holder($userId);
        AccessGrants::lock();
        $state = AccessGrants::state($kind->name(), $holder);
        if ($state['state'] === AccessGrants::GRANTED) {
            throw new Rejection(OfferAccess::ALREADY_GRANTED, 'Přístup už máš udělený, vypnout ho jde v Účtu.', $state);
        }

        return AccessGrants::write($context, $kind->name(), $holder, AccessGrants::DECLINED);
    }
}

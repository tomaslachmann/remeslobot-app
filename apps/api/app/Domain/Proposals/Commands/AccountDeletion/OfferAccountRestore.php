<?php

namespace App\Domain\Proposals\Commands\AccountDeletion;

use App\Domain\Actions\Rejection;
use App\Domain\Company\OwnMemberships;
use App\Domain\Users\Deletion\AccountDeletion;
use App\Support\Tenancy\UserContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Přihlášení v ochranné lhůtě (#323): v rozhovoru řemeslníka se objeví karta „Obnovit účet?“, v jeho nejstarší firmě,
 * obnovení platí pro celý účet. Odmítnutá karta se nabídne znovu při dalším přihlášení. Klíč je přihlášení (token).
 */
final class OfferAccountRestore implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $userId, public string $tokenId) {}

    /** @throws Rejection lhůta na obnovení mezitím skončila; úloha se zopakuje a skončí */
    public function handle(AccountDeletionCards $cards): void
    {
        $company = UserContext::run($this->userId, fn (): ?array => OwnMemberships::active()[0] ?? null);
        if ($company !== null && AccountDeletion::of($this->userId)?->restorable() === true) {
            $cards->raise($company['company_id'], $this->userId, "account-restore:{$this->tokenId}");
        }
    }
}

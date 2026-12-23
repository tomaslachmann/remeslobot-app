<?php

namespace App\Domain\Company\ReducedMode\Reasons\AccountDeletion;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Membership;
use App\Domain\Company\OwnMemberships;
use App\Domain\Users\Deletion\AccountDeletion;
use App\Domain\Users\Deletion\AccountDeletionChanged;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use RuntimeException;

/**
 * V ochranné lhůtě Bára zprávy zákazníků dál přijímá a potvrzuje, ale nic nového nedomlouvá (orchestrátor v #323): to
 * je úsporný režim. Firma do něj jde, když mají účet ke smazání všichni, kdo v ní jsou, a vrátí se, jakmile některý
 * účet obnoví; firma, ve které je ještě někdo další, běží dál. Rozhoduje stav účtů v okamžiku zpracování a přepínač
 * bez změny nic nezapíše, takže opakování nevadí.
 */
final readonly class SwitchForAccountDeletion implements ShouldQueue
{
    public function __construct(private Actions $actions) {}

    public function handle(AccountDeletionChanged $event): void
    {
        foreach (UserContext::run($event->userId, fn () => OwnMemberships::active()) as $membership) {
            $companyId = $membership['company_id'];
            $switch = $this->abandoned($companyId) ? SwitchReducedMode::enter(AccountDeletionReason::NAME) : SwitchReducedMode::leave(AccountDeletionReason::NAME);
            $result = $this->actions->run(Actor::system($companyId), $switch);
            if (! $result->ok()) {
                throw new RuntimeException("Úsporný režim kvůli smazání účtu nejde přepnout: {$result->reason}");
            }
        }
    }

    /** Mají účet ke smazání všichni aktivní členové firmy? */
    private function abandoned(string $companyId): bool
    {
        return array_all(
            CompanyContext::run($companyId, fn (): array => Membership::activeUserIds()),
            fn (string $userId): bool => AccountDeletion::of($userId) !== null,
        );
    }
}

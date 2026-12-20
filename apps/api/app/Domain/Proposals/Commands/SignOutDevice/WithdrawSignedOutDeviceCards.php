<?php

namespace App\Domain\Proposals\Commands\SignOutDevice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\OwnMemberships;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Withdrawals\System\SystemWithdrawal;
use App\Domain\Users\Actions\SignOutOtherDevice;
use App\Domain\Users\Devices\DeviceSignedOut;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Zařízení se odhlásilo jinou cestou (z Účtu, obyčejným odhlášením, vypršením tokenu, kartou v jiné firmě) a čekající
 * karta „Odhlásit zařízení …?“ ({@see SignOutDeviceCommand}) by chtěla odhlásit zařízení, které už není (živá zkouška
 * #2146 C4: Bára dál posílala kartu potvrdit). Karta pozbyla smyslu, proto ji systém stáhne (mechanismem #1717 A3,
 * {@see SystemWithdrawal}) s důvodem {@see DeviceSignedOutWithdrawal}: Bára dostane fakt `device_signed_out` u výsledku karty ve svých podkladech,
 * v rozhovoru se nic nového neukáže a tah to nespustí. Karta, kterou řemeslník schválil a která zařízení sama odhlásila,
 * už nečeká, takže ji stažení mine.
 *
 * Karta zařízení, na kterém se mezitím jen přihlásil znovu (zařízení zůstává), se tu nestahuje: neprojde až při souhlasu
 * (`signed_in_again`, {@see SignOutOtherDevice}).
 *
 * Běží z fronty po commitu odhlášení, v každé aktivní firmě uživatele. Stažení má klíč zařízení a karty, opakování nic
 * nezdvojí; souběh se souhlasem rozhodne podmíněný zápis akce stažení.
 */
final readonly class WithdrawSignedOutDeviceCards implements ShouldQueue
{
    public function __construct(private Actions $actions) {}

    public function handle(DeviceSignedOut $event): void
    {
        foreach (UserContext::run($event->userId, fn () => OwnMemberships::active()) as $membership) {
            $companyId = $membership['company_id'];
            foreach (CompanyContext::run($companyId, fn () => $this->pending($event->deviceId)) as $card) {
                $this->actions->run(Actor::assistant($companyId), new WithdrawProposal($card, withdrawal: DeviceSignedOutWithdrawal::REASON), "device_signed_out:{$event->deviceId}:withdraw:{$card}");
            }
        }
    }

    /**
     * Čekající karty odhlášení zařízení `$deviceId` ve firmě z kontextu.
     *
     * @return list<string>
     */
    private function pending(string $deviceId): array
    {
        return array_values(Proposal::query()->where('type', ApprovalType::NAME)->where('status', ProposalStatus::Pending)
            ->where('payload->command->type', SignOutDeviceCommand::NAME)
            ->where('payload->command->input->device_id', strtolower($deviceId))
            ->orderBy('created_at')->get()->map(fn (Proposal $card): string => $card->id)->all());
    }
}

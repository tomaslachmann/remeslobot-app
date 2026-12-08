<?php

namespace App\Domain\Demo\Calendar;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Calendar\Entries\BusyTime\BusyTimeEntries;
use App\Domain\Calendar\Stored\Absence\MemberAbsence;
use App\Domain\Calendar\Stored\BusyTime\MemberBusyTime;
use App\Domain\Company\Membership;

/**
 * Ukázkové obsazení a nepřítomnost řemeslníka pro `demo:seed` (#603), aby šly vyzkoušet
 * databázové zdroje kalendáře. Zapisuje jen systém: obsazení a nepřítomnost z věty řemeslníka
 * jsou #313 a #314. Obsazení se zapíše jako řečené (`said`), jiný ukázkový původ tabulka nezná.
 */
final readonly class RecordDemoCalendar implements Action, ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, WithoutArea
{
    /**
     * @param  string  $busyFrom  začátek obsazení (ISO 8601 s posunem)
     * @param  string  $busyTo  konec obsazení (ISO 8601 s posunem)
     * @param  string  $absenceFirstDay  první den nepřítomnosti v pásmu firmy (Y-m-d)
     * @param  string  $absenceReturnDate  den návratu v pásmu firmy (Y-m-d)
     */
    public function __construct(
        public string $workerUserId,
        public string $busyFrom,
        public string $busyTo,
        public string $absenceFirstDay,
        public string $absenceReturnDate,
    ) {}

    /** @throws Rejection `demo_only`, `member_not_active` */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('demo_only', 'Ukázkový kalendář zapisuje jen demo:seed.');
        }
        $member = Membership::activeFor($this->workerUserId)
            ?? throw new Rejection('member_not_active', 'Ukázkový řemeslník není aktivní člen firmy.');
        $busy = MemberBusyTime::query()->create([
            'membership_id' => $member->id, 'source' => BusyTimeEntries::SAID, 'during' => "[{$this->busyFrom},{$this->busyTo})",
        ]);
        $absence = MemberAbsence::query()->create([
            'membership_id' => $member->id, 'state' => MemberAbsence::ACTIVE, 'during' => "[{$this->absenceFirstDay},{$this->absenceReturnDate})",
        ]);

        return ['busy_time_id' => $busy->id, 'absence_id' => $absence->id];
    }
}

<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Events\AppointmentCancelled;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use Illuminate\Database\Eloquent\Builder;

/**
 * Když termín přestane čekat (domluvený, uvolněný, zrušený), parťák stáhne otázky řemeslníkovi,
 * na které už není co odpovědět: „Uvolnit, nebo ještě počkat?“ k termínu a srážku, kde je termín
 * jedním z podržení. Stažená otázka se nepřipomíná. Odpověď, která mezitím přišla, vyhrává
 * (`already_decided`). Klíč je z ID události a návrhu.
 */
final readonly class StaleQuestions implements Consumer
{
    private const array ENDING = [AppointmentAgreed::class, AppointmentReleased::class, AppointmentCancelled::class];

    public function __construct(private Proposals $proposals) {}

    public function name(): string
    {
        return 'appointments.stale_questions';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if (array_filter(self::ENDING, fn (string $type) => $event->is($type)) === []) {
            return;
        }
        $id = $event->aggregateId;
        /** @var list<string> $pending */
        $pending = Proposal::query()
            ->where('subject_type', AppointmentSubject::NAME)
            ->where('type', 'question')
            ->where('status', ProposalStatus::Pending->value)
            ->where(fn (Builder $query) => $query->where('subject_id', $id)->orWhere('payload->kept_appointment_id', $id))
            ->pluck('id')->all();

        foreach ($pending as $proposalId) {
            $this->proposals->withdraw(Actor::assistant($event->companyId), $proposalId, "appointment:{$id}:withdraw:{$proposalId}:{$event->id}");
        }
    }
}

<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Events\AppointmentCancelled;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use Illuminate\Database\Eloquent\Builder;

/**
 * Když termín přestane čekat (domluvený, uvolněný, zrušený), parťák stáhne otázky řemeslníkovi,
 * na které už není co odpovědět: „Uvolnit, nebo ještě počkat?“ k termínu, srážku, kde je termín
 * jedním z podržení, otázku k podržení z tahu (`appointment_request`, #345 G1), která patří do
 * místnosti tahu, a návrh řešení srážky, když se změní kterýkoli z jeho dvou termínů (`other_appointment_id`,
 * review #1322 S1). Otázku k termínu pozná podle `appointment_id` v obsahu, ne podle subjektu. Když
 * termín dostane nový čas, stáhne otázky ke staršímu času (review #185, N1). Stažená otázka se
 * nepřipomíná. Odpověď, která mezitím přišla, vyhrává (`already_decided`). Klíč je z ID události
 * a návrhu.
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
        $id = $event->aggregateId;
        $query = Proposal::query()
            ->where('type', 'question')
            ->where('status', ProposalStatus::Pending->value);

        if (array_filter(self::ENDING, fn (string $type) => $event->is($type)) !== []) {
            $query->where(fn (Builder $query) => $query->where('payload->appointment_id', $id)->orWhere('payload->kept_appointment_id', $id)->orWhere('payload->other_appointment_id', $id));
        } elseif ($event->is(AppointmentRequested::class) && ($event->payload['initial'] ?? true) === false) {
            // Nový čas: otázky ke staršímu času (nižší verze) stáhne, otázku k novému času nechá.
            $version = is_int($event->payload['version'] ?? null) ? $event->payload['version'] : 0;
            $query->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('payload->appointment_id', $id)->whereRaw("(payload->>'version')::int < ?", [$version]))
                ->orWhere(fn (Builder $query) => $query->where('payload->kept_appointment_id', $id)->whereRaw("(payload->>'kept_version')::int < ?", [$version]))
                ->orWhere(fn (Builder $query) => $query->where('payload->other_appointment_id', $id)->whereRaw("(payload->>'other_version')::int < ?", [$version])));
        } else {
            return;
        }
        /** @var list<string> $pending */
        $pending = $query->pluck('id')->all();

        foreach ($pending as $proposalId) {
            $this->proposals->withdraw(Actor::assistant($event->companyId), $proposalId, "appointment:{$id}:withdraw:{$proposalId}:{$event->id}");
        }
    }
}

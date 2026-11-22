<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Events\AppointmentCancelled;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Events\Consumer;
use App\Domain\Events\EventLog;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Question\Contents\CollisionResolution\CollisionResolutionContent;
use Illuminate\Database\Eloquent\Builder;

/**
 * Když termín přestane čekat (domluvený, uvolněný, zrušený), parťák stáhne otázky řemeslníkovi,
 * na které už není co odpovědět: „Uvolnit, nebo ještě počkat?“ k termínu, srážku, kde je termín
 * jedním z podržení, otázku k podržení z tahu (`appointment_request`, #345 G1), která patří do
 * místnosti tahu, a návrh řešení srážky, když se změní kterýkoli z jeho dvou termínů (`other_appointment_id`,
 * review #1322 S1). Otázku k termínu pozná podle `appointment_id` v obsahu, ne podle subjektu. Když
 * termín dostane nový čas, stáhne otázky ke staršímu času (review #185, N1). Nové podržení přes čas vítěze
 * karty řešení srážky kartu stáhne, protože věta o tom, kdo o čas přijde, ho nezná (review #1322 kolo 3, L2). Stažená otázka se
 * nepřipomíná. Odpověď, která mezitím přišla, vyhrává (`already_decided`). Klíč je z ID události
 * a návrhu.
 */
final readonly class StaleQuestions implements Consumer
{
    private const array ENDING = [AppointmentAgreed::class, AppointmentReleased::class, AppointmentCancelled::class];

    public function __construct(private Proposals $proposals, private LostHolds $lostHolds, private EventLog $log) {}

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
        } elseif ($event->is(AppointmentRequested::class)) {
            $query->whereIn('id', $this->overtakenResolutions($event));
        } else {
            return;
        }
        /** @var list<string> $pending */
        $pending = $query->pluck('id')->all();

        foreach ($pending as $proposalId) {
            $this->proposals->withdraw(Actor::assistant($event->companyId), $proposalId, "appointment:{$id}:withdraw:{$proposalId}:{$event->id}");
        }
    }

    /**
     * Čekající karty řešení srážky založené před novým podržením `$event`, jejichž vítěz by po domluvě podržení
     * uvolnil ({@see LostHolds::ifAgreed()}). Karta založená až po podržení ho ve větě už má.
     *
     * @return list<string>
     */
    private function overtakenResolutions(StoredEvent $event): array
    {
        $cards = Proposal::query()->where('type', 'question')->where('status', ProposalStatus::Pending->value)
            ->where('payload->kind', CollisionResolutionContent::NAME)->get();
        $raised = $this->log->latestOf(ProposalRaised::class, array_values(array_map(fn (Proposal $card) => $card->id, $cards->all())));
        $overtaken = [];

        foreach ($cards as $card) {
            $winnerId = $card->payload['appointment_id'] ?? null;
            $winner = is_string($winnerId) ? Appointment::query()->find($winnerId) : null;
            if (isset($raised[$card->id]) && $raised[$card->id]->seq < $event->seq && $winner !== null
                && in_array($event->aggregateId, $this->lostHolds->ifAgreed($winner), true)) {
                $overtaken[] = $card->id;
            }
        }

        return $overtaken;
    }
}

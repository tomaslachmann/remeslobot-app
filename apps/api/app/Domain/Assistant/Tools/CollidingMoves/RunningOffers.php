<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Nabídky nového času, které zákazníkům kvůli zapsanému času řemeslníka už odešly a čekají na jejich odpověď (#1611, review
 * #2326 L1). Zrušení zápisu je nestahuje, řemeslník se to jen dozví (zakladatel 23. 12. 2026: „Ano, nechat všechny tři (Doporučeno)“).
 */
final readonly class RunningOffers
{
    /** Věta pro výsledek zrušení záznamu `$entryId`: komu nabídka běží a na kdy; prázdná, když nikomu. TODO(#746): bez evalu. */
    public function text(ToolRun $run, string $entryId, Timezone $timezone): string
    {
        $offers = CompanyContext::run($run->turn->companyId, function () use ($run, $entryId, $timezone): array {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $cards = Proposal::query()->where('subject_type', $subject->type)->where('subject_id', $subject->id)->where('status', ProposalStatus::Answered)
                ->whereJsonContains('payload->command->input->items', [['entry_id' => $entryId]])->get();
            $offers = [];
            foreach (WaitingMoves::itemsOf(array_values($cards->all())) as $item) {
                /** @var array{customer: string|null, entry_id: string, propose: array{appointment_id: string}, message: array{starts_at: string}} $item */
                $start = $item['entry_id'] === $entryId ? IsoTimeRange::instant($item['message']['starts_at']) : null;
                if ($start !== null && self::runs($item['propose']['appointment_id'], $start)) {
                    $offers[] = ($item['customer'] ?? 'zákazník beze jména').' '.SpokenTime::on($start, $timezone);
                }
            }

            return $offers;
        });

        return $offers === [] ? ''
            : ' Těmto zákazníkům kvůli tomu času běží nabídka nového termínu, zrušením nezmizela a čeká na jejich odpověď: '.implode('; ', $offers).'. Domluvené termíny platí, dokud zákazník nový nepotvrdí. Řekni mu to.';
    }

    /**
     * Čeká na zákazníka právě čas z karty? Domluvený termín má nabídku ve vlastním záznamu, nepotvrzený se posunul sám
     * (`ProposeAppointmentTime`); termín, který karta přeskočila nebo který má už zase jiný čas, neplatí.
     */
    private static function runs(string $appointmentId, CarbonImmutable $start): bool
    {
        return Appointment::query()->where(fn (Builder $query) => $query->whereKey($appointmentId)->orWhere('replaces_appointment_id', $appointmentId))
            ->where('state', AppointmentState::AwaitingCustomer)->get()
            ->contains(fn (Appointment $offer): bool => $offer->startsAt()->getTimestamp() === $start->getTimestamp());
    }
}

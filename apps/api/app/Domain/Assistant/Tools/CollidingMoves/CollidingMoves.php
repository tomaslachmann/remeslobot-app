<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Calendar\AppointmentParts;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CalendarCollisions;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\PendingApprovals;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Termíny, do kterých padl právě zapsaný čas řemeslníka (#1611, UC-3; zakladatel 25. 11. 2026: „Zapsat a nabídnout
 * přesuny (Doporučeno)“): zápis platí hned a k němu vznikne jedna karta, která každému z nich navrhne volný čas po
 * návratu. Společné nepřítomnosti (`record_absence`) i obsazenému času (`record_busy_time`). Model tu nic nevybírá:
 * které termíny to jsou, ví kalendář, nový čas a zprávu složí {@see MoveOffer} a provede je {@see MoveAppointmentsCommand}.
 *
 * Jeden zápis má nejvýš jednu kartu (`group_key` podle ID záznamu), i když ho tah zopakuje nebo ji řemeslník odmítl.
 * Novější zápis přes týž termín starší čekající kartu stáhne a zrušený záznam také ({@see self::withdraw()}): z čeho
 * přesun vyšel, už neplatí. Termín, který na kartu nejde, dostane model s důvodem.
 *
 * TODO(#746): texty pro model bez evalu.
 *
 * @phpstan-import-type CalendarPart from AppointmentParts
 */
final readonly class CollidingMoves
{
    /** Věta popisu obou nástrojů zápisu: co se s termíny stane a co má Bára říct. */
    public const string GUIDE = 'Termíny v tom čase se zápisem samy nepřesunou ani nezruší: výsledek je ukáže a řekne, na kdy je navrhuje přesunout. Řekni řemeslníkovi obojí a zeptej se, jestli to tak má zákazníkům odejít; přesun těch termínů už sama nevolej.';

    /** Nadpis a konec věty karty; mezi nimi je řádek na každý termín. */
    private const string CARD = "Přesun termínů z času, který je teď zabraný:\n%s\nKaždému zákazníkovi napíšu, že termín potřebujeme přesunout, a zeptám se, jestli se mu nový čas hodí. Domluvené termíny platí, dokud zákazník nový nepotvrdí. Můžu to poslat?";

    private const string OVER_LIMIT = 'nad počet termínů, které jde navrhnout najednou.';

    public function __construct(private WorkerSchedule $schedule, private CalendarCollisions $collisions, private MoveOffer $offers, private Proposals $proposals) {}

    /**
     * Výsledek zápisu záznamu `$entryId` na čas `$during`: `$text` nástroje, termíny v tom čase a návrh jejich přesunu.
     * Volá se po zápisu a mimo transakci (hledání času se ptá na cesty).
     */
    public function outcome(ToolCall $call, ToolRun $run, Result $result, string $text, mixed $entryId, TimeRange $during, Timezone $timezone): ToolOutcome
    {
        $worker = TradesmanCalendar::worker($run);
        $recorded = ToolOutcome::fromAction($result, $text.$this->collisions->text($run, $worker, $during, $timezone));
        $now = CarbonImmutable::now();
        if (! is_string($entryId) || $during->end <= $now) {
            return $recorded;
        }
        $company = $run->turn->companyId;
        $raised = CompanyContext::run($company, fn (): ?Proposal => Proposal::query()->where('group_key', self::group($entryId))->orderByDesc('created_at')->first());
        if ($raised !== null) {
            return in_array($raised->status, ProposalStatus::open(), true) ? $recorded->waitingCard($raised->id) : $recorded;
        }
        $upcoming = new TimeRange(max($during->start, $now), $during->end);
        /** @var array<string, CalendarPart> $colliding první část každého termínu, v pořadí začátku */
        $colliding = [];
        foreach (CompanyContext::run($company, fn () => $this->schedule->between($worker, $upcoming, $timezone)) as $part) {
            $colliding[$part['appointment_id']] ??= $part;
        }
        [$items, $rows, $left] = $this->offers($call, $run, $colliding, $during, $timezone);
        if ($items === []) {
            return $recorded->saying($recorded->text.($left === [] ? '' : ' Přesun jsem nenavrhla žádný.'.self::left($left)));
        }

        return $this->raise($call, $run, $recorded, $entryId, $items, $rows, $left);
    }

    /** Stáhne čekající návrh přesunů ze zrušeného záznamu `$entryId`; věta pro model, prázdná, když žádný nečekal. */
    public function withdraw(ToolRun $run, string $entryId): string
    {
        $waiting = CompanyContext::run($run->turn->companyId, fn (): mixed => Proposal::query()->where('group_key', self::group($entryId))->whereIn('status', ProposalStatus::open())->value('id'));

        return is_string($waiting) && $this->proposals->withdraw($run->actor(), $waiting, "{$run->idempotencyKey}:withdraws:{$waiting}")->ok()
            ? ' Návrh přesunout termíny z toho času už neplatí, zákazníkům nic neodešlo; řekni mu to.' : '';
    }

    /**
     * Položky karty, jejich řádky a termíny, které na ni nejdou, s důvodem. Každý termín dostane jiný den, ať se návrhy
     * nepřekrývají.
     *
     * @param  array<string, CalendarPart>  $colliding
     * @return array{list<array<string, mixed>>, list<string>, list<string>}
     */
    private function offers(ToolCall $call, ToolRun $run, array $colliding, TimeRange $during, Timezone $timezone): array
    {
        $items = [];
        $rows = [];
        $left = [];
        $days = [];
        foreach ($colliding as $id => $part) {
            $who = ($part['customer'] ?? 'zákazník beze jména').' ('.$part['job'].')';
            $was = SpokenTime::of(CarbonImmutable::parse($part['start']), $timezone);
            $offer = count($items) < MoveAppointmentsCommand::MAX_ITEMS ? $this->offers->of($call, $run, $id, $part, $during, $days, $timezone) : self::OVER_LIMIT;
            if (is_string($offer)) {
                $left[] = "{$who}, {$was}: {$offer}";

                continue;
            }
            [$item, $start] = $offer;
            $items[] = $item;
            $days[] = (string) $timezone->localDate($start);
            $rows[] = "{$who}: místo {$was} navrhnu ".SpokenTime::of($start, $timezone);
        }

        return [$items, $rows, $left];
    }

    /**
     * Založí kartu v rozhovoru řemeslníka; starší čekající karta přesunů s některým z těch termínů se napřed stáhne.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $rows
     * @param  list<string>  $left
     */
    private function raise(ToolCall $call, ToolRun $run, ToolOutcome $recorded, string $entryId, array $items, array $rows, array $left): ToolOutcome
    {
        $input = ['items' => $items];
        $moved = MoveAppointmentsCommand::appointmentIds($input);
        [$subject, $older] = CompanyContext::run($run->turn->companyId, function () use ($run, $moved): array {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);

            return [$subject, self::sharing($subject, $moved)];
        });
        foreach ($older as $id) {
            // Kartu, kterou mezitím vyřídil, stáhnout nejde: její termíny pak mají novou verzi a tahle je přeskočí.
            $this->proposals->withdraw($run->actor(), $id, "{$run->idempotencyKey}:replaces:{$id}");
        }
        $deferral = new Deferral($subject, sprintf(self::CARD, implode("\n", $rows)), new CommandCall(MoveAppointmentsCommand::NAME, $input));
        $raised = $this->proposals->raise($run->actor(), $run->approval($call, $deferral, self::group($entryId)));
        $cardId = RaisedProposal::id($raised);
        if ($cardId === null) {
            return $recorded->saying("{$recorded->text} Přesun termínů se nepodařilo připravit: {$raised->reason}");
        }

        return (new ToolOutcome(
            $recorded->text.' Navrhla jsem jejich přesun, zatím se nic nezměnilo a zákazníkům nic neodešlo. '.implode('. ', $rows).'.'.self::left($left),
            actionInvocationId: $recorded->actionInvocationId,
            proposalId: $cardId,
        ))->waitingCard();
    }

    /**
     * Čekající karty přesunů, které už některý z termínů `$appointmentIds` nesou.
     *
     * @param  list<string>  $appointmentIds
     * @return list<string>
     */
    private static function sharing(SubjectRef $subject, array $appointmentIds): array
    {
        return array_values(PendingApprovals::ofCommand($subject, MoveAppointmentsCommand::NAME, [])
            ->filter(fn (Proposal $card): bool => array_intersect(MoveAppointmentsCommand::appointmentIds(data_get($card->payload, 'command.input')), $appointmentIds) !== [])
            ->map(fn (Proposal $card): string => $card->id)->all());
    }

    /**
     * Termíny bez návrhu pro model, nejvýš {@see CalendarCollisions::MAX_LISTED}.
     *
     * @param  list<string>  $left
     */
    private static function left(array $left): string
    {
        if ($left === []) {
            return '';
        }
        $more = count($left) - CalendarCollisions::MAX_LISTED;

        return ' Bez návrhu zůstávají, řekni mu je i s důvodem: '.implode(' ', array_slice($left, 0, CalendarCollisions::MAX_LISTED)).($more > 0 ? " A ještě další, počet: {$more}." : '');
    }

    private static function group(string $entryId): string
    {
        return "colliding_moves:{$entryId}";
    }
}

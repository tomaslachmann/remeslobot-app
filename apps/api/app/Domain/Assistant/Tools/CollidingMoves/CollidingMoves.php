<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Appointments\Travel\WindowTravel;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CalendarCollisions;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\OfferAppointment\OfferedTimeText;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\PendingApprovals;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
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
 * V rozhovoru čeká vždy jen jedna taková karta: další zápis („ve středu a ve čtvrtek mám obsazeno“ jsou dva) převezme
 * termíny čekající karty a časy všech spočítá znovu, aby nenavrhovala čas, který mezitím zabral. Zrušený záznam své
 * termíny z karty vezme zpět ({@see self::cancelled()}). Opakované volání téhož zápisu další kartu nezaloží (`group_key`
 * podle ID záznamu), ani když ji řemeslník odmítl. Termín, který na kartu nejde, dostane model s důvodem.
 *
 * S platnou dohodou o termínech kartu hned schválí dohoda a Bára zákazníkům napíše sama, bez ní karta čeká na řemeslníka
 * ({@see MovesByAgreement}).
 *
 * TODO(#746): texty pro model bez evalu.
 *
 * @phpstan-type Move array{appointment_id: string, customer: string|null, job: string, entry_id: string, start: CarbonImmutable, after: CarbonImmutable}
 */
final readonly class CollidingMoves
{
    /** Věta popisu obou nástrojů zápisu: co se s termíny stane a co má Bára říct. */
    public const string GUIDE = 'Termíny v tom čase se zápisem samy nepřesunou ani nezruší: výsledek je ukáže a řekne, na kdy je navrhuje přesunout a jestli to čeká na jeho ano, nebo to podle dohody o termínech zákazníkům píšeš sama. Řekni řemeslníkovi obojí; jen když to čeká, zeptej se, jestli to tak má zákazníkům odejít. Přesun těch termínů už sama nevolej.';

    /** Nadpis a konec věty karty; mezi nimi je řádek na každý termín i se zněním zprávy. */
    private const string CARD = "Přesun termínů z času, který je teď zabraný:\n%s\nDomluvené termíny platí, dokud zákazník nový nepotvrdí. ".OfferedTimeText::DEADLINE_NOTE.' Můžu to poslat?';

    private const string OVER_LIMIT = 'nad počet termínů, které jde navrhnout najednou.';

    public function __construct(private WorkerSchedule $schedule, private CalendarCollisions $collisions, private MoveOffer $offers, private Proposals $proposals, private MovesByAgreement $agreement) {}

    /**
     * Výsledek zápisu záznamu `$entryId` na čas `$during`: `$text` nástroje, termíny v tom čase a návrh jejich přesunu.
     * Volá se po zápisu a mimo transakci (hledání času se ptá na cesty).
     */
    public function outcome(ToolCall $call, ToolRun $run, Result $result, string $text, mixed $entryId, TimeRange $during, Timezone $timezone): ToolOutcome
    {
        $worker = TradesmanCalendar::worker($run);
        $recorded = ToolOutcome::fromAction($result, $text.$this->collisions->text($run, $worker, $during, $timezone));
        $resumed = $this->agreement->resumed($run, $recorded);
        if ($resumed !== null) {
            return $resumed;
        }
        $waiting = $this->waiting($run);
        $now = CarbonImmutable::now();
        if (! is_string($entryId) || $during->end <= $now) {
            return $this->agreement->unchanged($run, $recorded, $waiting);
        }
        $company = $run->turn->companyId;
        $group = "colliding_moves:{$entryId}";
        $raised = CompanyContext::run($company, fn (): ?Proposal => Proposal::query()->where('group_key', $group)->orderByDesc('created_at')->first());
        if ($raised !== null) {
            return $this->repeated($run, $recorded, $raised, $waiting);
        }
        $upcoming = new TimeRange(max($during->start, $now), $during->end);
        $colliding = [];
        foreach (CompanyContext::run($company, fn () => $this->schedule->between($worker, $upcoming, $timezone)) as $part) {
            $colliding[$part['appointment_id']] ??= [
                'appointment_id' => $part['appointment_id'], 'customer' => $part['customer'], 'job' => $part['job'],
                'entry_id' => $entryId, 'start' => CarbonImmutable::parse($part['start']), 'after' => $during->end,
            ];
        }
        $items = self::itemsOf($waiting);
        // Zápis, který se čekající karty netýká (nepadá do něj termín ani navržený čas), ji nechá být.
        if ($colliding === [] && ! array_any($items, fn (array $item): bool => self::within(data_get($item, 'propose.parts'), $during))) {
            return $this->agreement->unchanged($run, $recorded, $waiting);
        }

        return $this->replan($call, $run, $recorded, $group, [...self::moves($items), ...$colliding], $waiting, $timezone);
    }

    /**
     * Výsledek zrušení záznamu `$entryId`: jeho termíny na čekající kartě přesouvat netřeba.
     * Zbydou-li na ní termíny jiného zápisu, vznikne pro ně karta znovu; jinak se jen stáhne.
     */
    public function cancelled(ToolCall $call, ToolRun $run, ToolOutcome $recorded, string $entryId, Timezone $timezone): ToolOutcome
    {
        $resumed = $this->agreement->resumed($run, $recorded);
        if ($resumed !== null) {
            return $resumed;
        }
        $waiting = $this->waiting($run);
        $items = self::itemsOf($waiting);
        $kept = array_values(array_filter($items, fn (array $item): bool => data_get($item, 'entry_id') !== $entryId));
        if (count($kept) === count($items)) {
            return $this->agreement->unchanged($run, $recorded, $waiting);
        }
        $told = $recorded->saying($recorded->text.' Návrh přesunout termíny z toho času už neplatí, zákazníkům nic neodešlo; řekni mu to.');

        return $this->replan($call, $run, $told, "colliding_moves:{$entryId}:rest", self::moves($kept), $waiting, $timezone);
    }

    /**
     * Opakované volání téhož zápisu: kartu nezakládá, čekající ukáže i s navrženými časy. Když předchozí běh po založení
     * nestihl stáhnout starší karty, stáhne je teď.
     *
     * @param  list<Proposal>  $waiting
     */
    private function repeated(ToolRun $run, ToolOutcome $recorded, Proposal $raised, array $waiting): ToolOutcome
    {
        if (! in_array($raised->status, ProposalStatus::open(), true)) {
            return $recorded;
        }
        $this->withdraw($run, array_filter($waiting, fn (Proposal $card): bool => $card->id !== $raised->id && $card->created_at <= $raised->created_at));
        $text = $raised->payload['text'] ?? '';

        return $this->agreement->decided($run, $recorded, $raised->id)
            ?? $recorded->saying($recorded->text.' Přesun už je navržený: '.(is_string($text) ? $text : ''))->waitingCard($raised->id);
    }

    /**
     * Karta s termíny `$moves` a nově spočítanými časy místo čekajících karet `$older`. Ty se stáhnou až po založení nové,
     * aby při neúspěchu nezbyla žádná; kartu, kterou řemeslník mezitím vyřídil, stáhnout nejde a její termíny pak nová
     * podle verze přeskočí.
     *
     * @param  array<string, Move>  $moves
     * @param  list<Proposal>  $older
     */
    private function replan(ToolCall $call, ToolRun $run, ToolOutcome $recorded, string $group, array $moves, array $older, Timezone $timezone): ToolOutcome
    {
        [$items, $rows, $left] = $this->offers($call, $run, $moves, $timezone);
        if ($items === []) {
            $this->withdraw($run, $older);

            return $left === [] ? $recorded : $recorded->saying($recorded->text.' Přesun jsem nenavrhla žádný.'.self::left($left));
        }
        $subject = CompanyContext::run($run->turn->companyId, fn () => app(TurnSubjects::class)->proposalSubjectOf($run->turn));
        $deferral = new Deferral($subject, sprintf(self::CARD, implode("\n", $rows)), new CommandCall(MoveAppointmentsCommand::NAME, ['items' => $items]));
        $raised = $this->proposals->raise($run->actor(), $run->approval($call, $deferral, $group));
        $cardId = RaisedProposal::id($raised);
        if ($cardId === null) {
            return $recorded->saying("{$recorded->text} Přesun termínů se nepodařilo připravit: {$raised->reason}".($older === [] ? '' : ' Dřív navržený přesun čeká beze změny.'));
        }
        $this->withdraw($run, $older);

        return $this->agreement->decided($run, $recorded, $cardId, self::left($left)) ?? (new ToolOutcome(
            $recorded->text.' Navrhla jsem přesun, zatím se nic nezměnilo a zákazníkům nic neodešlo'.($older === [] ? '' : '; nahrazuje dřívější návrh').'. '.implode(' ', $rows).self::left($left),
            actionInvocationId: $recorded->actionInvocationId,
            proposalId: $cardId,
        ))->waitingCard();
    }

    /**
     * Položky karty, jejich řádky a termíny, které na ni nejdou, s důvodem. Každý termín dostane jiný den, ať se návrhy
     * nepřekrývají. Čas na hledání cest je jeden pro celou kartu; po něm se další časy berou jen z kalendáře.
     *
     * @param  array<string, Move>  $moves
     * @return array{list<array<string, mixed>>, list<string>, list<string>}
     */
    private function offers(ToolCall $call, ToolRun $run, array $moves, Timezone $timezone): array
    {
        uasort($moves, fn (array $one, array $other): int => $one['start'] <=> $other['start']);
        $lookupUntil = WindowTravel::lookupUntil();
        $items = $rows = $left = $days = [];
        foreach ($moves as $move) {
            $who = ($move['customer'] ?? 'zákazník beze jména')." ({$move['job']})";
            $was = SpokenTime::of($move['start'], $timezone);
            $offer = count($items) < MoveAppointmentsCommand::MAX_ITEMS ? $this->offers->of($call, $run, $move, $days, $items === [] || microtime(true) < $lookupUntil, $timezone) : self::OVER_LIMIT;
            if (is_string($offer)) {
                $left[] = "{$who}, {$was}: {$offer}";

                continue;
            }
            [$item, $start, $text] = $offer;
            $items[] = $item;
            $days[] = (string) $timezone->localDate($start);
            $rows[] = "{$who}: teď {$was}, navrhnu ".SpokenTime::of($start, $timezone).". Napíšu: „{$text}“";
        }

        return [$items, $rows, $left];
    }

    /** @return list<Proposal> čekající karty přesunů v rozhovoru řemeslníka, od nejstarší */
    private function waiting(ToolRun $run): array
    {
        return CompanyContext::run($run->turn->companyId, fn (): array => array_values(
            PendingApprovals::ofCommand(app(TurnSubjects::class)->proposalSubjectOf($run->turn), MoveAppointmentsCommand::NAME, [])->all(),
        ));
    }

    /** @param  array<Proposal>  $cards */
    private function withdraw(ToolRun $run, array $cards): void
    {
        foreach ($cards as $card) {
            $this->proposals->withdraw($run->actor(), $card->id, "{$run->idempotencyKey}:replaces:{$card->id}");
        }
    }

    /**
     * @param  list<Proposal>  $cards
     * @return list<array<string, mixed>>
     */
    private static function itemsOf(array $cards): array
    {
        /** @var list<array<string, mixed>> */
        return array_merge(...array_map(fn (Proposal $card): array => (array) data_get($card->payload, 'command.input.items'), $cards));
    }

    /**
     * Termíny z položek čekající karty ({@see MoveAppointmentsCommand::item()}) pro nový výpočet časů.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, Move>
     */
    private static function moves(array $items): array
    {
        $moves = [];
        foreach ($items as $item) {
            /** @var array{customer: string|null, job: string, entry_id: string, after: string, propose: array{appointment_id: string, previous_parts: non-empty-list<array{starts_at: string}>}} $item */
            $id = $item['propose']['appointment_id'];
            $moves[$id] = [
                'appointment_id' => $id, 'customer' => $item['customer'], 'job' => $item['job'], 'entry_id' => $item['entry_id'],
                'start' => CarbonImmutable::parse($item['propose']['previous_parts'][0]['starts_at']), 'after' => CarbonImmutable::parse($item['after']),
            ];
        }

        return $moves;
    }

    /** Zasahuje některá z částí `$parts` (z obsahu karty) do času `$range`? */
    private static function within(mixed $parts, TimeRange $range): bool
    {
        return array_any(IsoTimeRange::listFromFields($parts) ?? [], fn (TimeRange $part): bool => $part->start < $range->end && $part->end > $range->start);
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
}

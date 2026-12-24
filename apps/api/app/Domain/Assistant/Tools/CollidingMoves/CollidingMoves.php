<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Travel\WindowTravel;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CalendarCollisions;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\OfferAppointment\OfferedTimeText;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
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
 * V rozhovoru čeká vždy jen jedna taková karta: další zápis („ve středu a ve čtvrtek mám obsazeno“ jsou dva) převezme
 * termíny čekající karty a časy všech spočítá znovu, aby nenavrhovala čas, který mezitím zabral. Zrušený záznam své
 * termíny z karty vezme zpět ({@see self::cancelled()}). Opakované volání téhož zápisu další kartu nezaloží (`group_key`
 * podle ID záznamu), ani když ji řemeslník odmítl. Termín, který na kartu nejde, dostane model s důvodem.
 *
 * Když o termínech řemeslník něco řekl sám ({@see self::DECIDED}), karta nevznikne a zákazníkům nic neodejde; na zbylé
 * termíny čekající karty se dohoda už neptá ({@see CommandCall::$askedDespiteAgreement}). Na řemeslníka čeká i karta ze
 * zprávy, ve které některého zákazníka jmenoval ({@see self::NAMED}), z tahu, který sáhl na některý termín, a karta, která
 * nahradila kartu z dřívějšího tahu. Jinak ji s platnou dohodou o termínech vyřídí dohoda, ale až po odpovědi řemeslníkovi
 * nad celým deníkem tahu ({@see MovesByAgreement}); výsledek zápisu Báře řekne, komu a jaký čas pak napíše.
 *
 * TODO(#746): texty pro model bez evalu.
 *
 * @phpstan-type Move array{appointment_id: string, customer: string|null, job: string, entry_id: string, start: CarbonImmutable, after: CarbonImmutable}
 */
final readonly class CollidingMoves
{
    /** Pole obou nástrojů zápisu: řemeslník o termínech v tom čase něco řekl sám. Pozná to model z jeho slov (ADR 0041). */
    public const string DECIDED = 'appointments_decided';

    public const string DECIDED_DESCRIPTION = 'true, když řemeslník sám řekl, co bude s termíny v tom čase, i když jen s jedním z nich: zákazníkům to řekne sám („řeknu jim to sám“), s některým už je domluvený jinak („s Novákem jsme to dali na pátek“), chce některý přesunout nebo zrušit („Nováka zruš“), nebo jim zatím nemáš psát. Kvůli tomuhle zápisu pak zákazníkům nic nenapíšeš ani přesun nenavrhneš, výsledek ti jen řekne, kterých termínů se to týká. false, když o nich nic neřekl nebo chce, ať je přesuneš na volný čas ty.';

    /**
     * Pole obou nástrojů zápisu: řemeslník ve zprávě jmenoval některého zákazníka. Druhý údaj vedle {@see self::DECIDED},
     * který nechce úsudek, jen co ve zprávě je (živá zkouška 24. 12. 2026: u „s Novákem už jsem domluvený na pátek“ dal
     * model `false` 3× z 5). Rozhoduje jen ano/ne, jméno kód nečte (ADR 0041).
     */
    public const string NAMED = 'customer_named';

    public const string NAMED_DESCRIPTION = 'true, když řemeslník v té zprávě jmenoval některého zákazníka (jménem, příjmením nebo firmou), ať o něm řekl cokoli; false, když žádného nejmenoval. Se jmenovaným zákazníkem zákazníkům kvůli zápisu sama nepíšeš: návrh přesunu počká na jeho ano.';

    /** Věta popisu obou nástrojů zápisu: co se s termíny stane a co má Bára říct. */
    public const string GUIDE = 'Termíny v tom čase se zápisem samy nepřesunou ani nezruší. Když o nich řemeslník něco řekl sám, dej '.self::DECIDED.': true a zákazníkům kvůli zápisu nic neodejde. Jinak výsledek termíny ukáže a řekne, na kdy je navrhuje přesunout a jestli to čeká na jeho ano, nebo to podle dohody o termínech zákazníkům píšeš sama. Řekni řemeslníkovi obojí; jen když to čeká, zeptej se, jestli to tak má zákazníkům odejít. Navržený přesun už sama nevolej.';

    /** Výsledek zápisu, u kterého o termínech rozhodl řemeslník sám. */
    public const string HIS = ' Co s nimi, řekl řemeslník sám. Kvůli tomuhle zápisu jsem jejich zákazníkům nic nenapsala. Řekni mu, kterých termínů se zápis týká. Když chtěl některý zapsat na domluvený čas, přesunout nebo zrušit, udělej to teď příslušným nástrojem; když jim to řekne sám, nic dalšího nedělej. O termínu, o kterém nic neřekl, se zeptej, co s ním.';

    /** Konec výsledku, po kterém je rozhodnutí na řemeslníkovi: karta čeká, nebo nevznikla. */
    private const string CHOOSE = ' Termíny zůstávají, jak jsou; řekni to řemeslníkovi, ať se rozhodne.';

    /** Místo {@see self::CHOOSE}, když kartu po odpovědi vyřídí dohoda ({@see MovesByAgreement::afterAnswer()}): fakta o výsledku, bez slov o schvalování. */
    private const string SENDS = ' Domluvené termíny platí, dokud zákazník nový nepotvrdí. Když v tomhle tahu ještě některý termín zapíšeš, nabídneš, přesuneš nebo zrušíš, neodejde nic a návrh počká na řemeslníka.';

    /** Nadpis a konec věty karty; mezi nimi je řádek na každý termín i se zněním zprávy. */
    private const string CARD = "Přesun termínů z času, který je teď zabraný:\n%s\nDomluvené termíny platí, dokud zákazník nový nepotvrdí. ".OfferedTimeText::DEADLINE_NOTE.' Můžu to poslat?';

    private const string OVER_LIMIT = 'nad počet termínů, které jde navrhnout najednou.';

    public function __construct(private CalendarCollisions $collisions, private MoveOffer $offers, private Proposals $proposals, private MovesByAgreement $agreement, private WaitingMoves $waiting, private RunningOffers $running) {}

    /**
     * Výsledek zápisu záznamu `$entryId` na čas `$during`: `$text` nástroje, termíny v tom čase a návrh jejich přesunu.
     * Volá se po zápisu a mimo transakci (hledání času se ptá na cesty).
     */
    public function outcome(ToolCall $call, ToolRun $run, Result $result, string $text, mixed $entryId, TimeRange $during, Timezone $timezone): ToolOutcome
    {
        $parts = $this->collisions->parts($run, $during, $timezone);
        $recorded = ToolOutcome::fromAction($result, $text.CalendarCollisions::text($parts));
        $waiting = $this->waiting->of($run->turn);
        if (! is_string($entryId)) {
            return $recorded;
        }
        $colliding = [];
        foreach ($parts as $part) {
            $colliding[$part['appointment_id']] ??= [
                'appointment_id' => $part['appointment_id'], 'customer' => $part['customer'], 'job' => $part['job'],
                'entry_id' => $entryId, 'start' => CarbonImmutable::parse($part['start']), 'after' => $during->end,
            ];
        }
        $items = WaitingMoves::itemsOf($waiting);
        $taken = array_any($items, fn (array $item): bool => WaitingMoves::within(data_get($item, 'propose.parts'), $during));
        // Chybějící pole je bezpečná strana: zákazníkům nic neodejde.
        if (($call->input[self::DECIDED] ?? null) !== false) {
            return $this->decidedByHim($call, $run, $recorded, $entryId, $colliding, $taken, $waiting, $timezone);
        }
        $group = "colliding_moves:{$entryId}";
        $raised = CompanyContext::run($run->turn->companyId, fn (): ?Proposal => Proposal::query()->where('group_key', $group)->orderByDesc('created_at')->first());
        if ($raised !== null) {
            return $this->repeated($run, $recorded, $raised, $waiting, $timezone);
        }
        // Pole je ve schématu povinné; bez něj (volání mimo tah) platí bezpečná strana a návrh počká na řemeslníka.
        $named = ($call->input[self::NAMED] ?? null) !== false;
        // Zápis, který se čekající karty netýká (nepadá do něj termín ani navržený čas), ji nechá být; se jmenovaným
        // zákazníkem ale kartu tohoto tahu nenechá na dohodě.
        if ($colliding === [] && ! $taken && ! ($named && WaitingMoves::byAgreement($run->turn, $waiting) !== [])) {
            return $recorded;
        }

        return $this->replan($call, $run, $recorded, $group, [...WaitingMoves::moves($items), ...$colliding], $waiting, $timezone, $named);
    }

    /**
     * Řemeslník o termínech v zapsaném čase řekl něco sám ({@see self::DECIDED}; zakladatel 23. 12. 2026 k „zákazníkům to
     * řeknu sám“: „Ano, doplnit před sloučením (Doporučeno)“): přesun se nenavrhne, z čekající karty jeho termíny zmizí
     * a dohoda se neptá ani na zbylé: ani teď, ani u dalšího zápisu nebo zrušení (review #2326 S1). Karta, kterou tenhle tah
     * nechal na dohodě, se proto nahradí i beze změny termínů. Přání jen zpřísní, nic nepovolí.
     *
     * @param  array<string, Move>  $colliding
     * @param  bool  $taken  zápis zabral čas navržený čekající kartou, její časy se musí spočítat znovu
     * @param  list<Proposal>  $waiting
     */
    private function decidedByHim(ToolCall $call, ToolRun $run, ToolOutcome $recorded, string $entryId, array $colliding, bool $taken, array $waiting, Timezone $timezone): ToolOutcome
    {
        $told = $colliding === [] ? $recorded : $recorded->saying($recorded->text.self::HIS);
        $moves = WaitingMoves::moves(WaitingMoves::itemsOf($waiting));
        $kept = array_diff_key($moves, $colliding);

        return count($kept) === count($moves) && ! $taken && WaitingMoves::byAgreement($run->turn, $waiting) === [] ? $told
            : $this->replan($call, $run, $told, "colliding_moves:{$entryId}:others", $kept, $waiting, $timezone, tradesmanDecides: true);
    }

    /**
     * Výsledek zrušení záznamu `$entryId`: jeho termíny na čekající kartě přesouvat netřeba.
     * Zbydou-li na ní termíny jiného zápisu, vznikne pro ně karta znovu; jinak se jen stáhne. Nabídky, které kvůli záznamu
     * už odešly, běží dál a výsledek je řekne ({@see RunningOffers}).
     */
    public function cancelled(ToolCall $call, ToolRun $run, ToolOutcome $recorded, string $entryId, Timezone $timezone): ToolOutcome
    {
        $recorded = $recorded->saying($recorded->text.$this->running->text($run, $entryId, $timezone));
        $waiting = $this->waiting->of($run->turn);
        $items = WaitingMoves::itemsOf($waiting);
        $kept = array_values(array_filter($items, fn (array $item): bool => data_get($item, 'entry_id') !== $entryId));
        if (count($kept) === count($items)) {
            return $recorded;
        }
        $told = $recorded->saying($recorded->text.' Návrh přesunout termíny zrušeného záznamu už neplatí a jejich zákazníkům nic neodešlo; řekni mu to.');

        return $this->replan($call, $run, $told, "colliding_moves:{$entryId}:rest", WaitingMoves::moves($kept), $waiting, $timezone);
    }

    /**
     * Opakované volání téhož zápisu: kartu nezakládá, čekající ukáže i s navrženými časy. Když předchozí běh po založení
     * nestihl stáhnout starší karty, stáhne je teď.
     *
     * @param  list<Proposal>  $waiting
     */
    private function repeated(ToolRun $run, ToolOutcome $recorded, Proposal $raised, array $waiting, Timezone $timezone): ToolOutcome
    {
        if (! in_array($raised->status, ProposalStatus::open(), true)) {
            return $recorded->saying($recorded->text.' Přesun kvůli tomuhle zápisu už jsem jednou navrhla, znovu ho nenavrhuju.');
        }
        $this->waiting->withdraw($run, array_filter($waiting, fn (Proposal $card): bool => $card->id !== $raised->id && $card->created_at <= $raised->created_at));
        $text = $raised->payload['text'] ?? '';

        return $this->pending($run, $recorded->saying($recorded->text.' Přesun už je navržený: '.(is_string($text) ? $text : '')), $raised->id, WaitingMoves::byAgreement($run->turn, [$raised]) === [], $timezone, ' Zákazníkům zatím nic neodešlo.');
    }

    /**
     * Karta s termíny `$moves` a nově spočítanými časy místo čekajících karet `$older`. Ty se stáhnou až po založení nové,
     * aby při neúspěchu nezbyla žádná; kartu, kterou řemeslník mezitím vyřídil, stáhnout nejde a její termíny pak nová
     * podle verze přeskočí. Rozhoduje-li o některé z nahrazených karet jen řemeslník nebo čeká-li z dřívějšího tahu, platí
     * to i pro novou; stejně tak když tah sáhl na některý termín ({@see MovesByAgreement::touched()}).
     *
     * @param  array<string, Move>  $moves
     * @param  list<Proposal>  $older
     * @param  bool  $tradesmanDecides  o kartě rozhoduje jen řemeslník, dohoda ji nevyřídí
     */
    private function replan(ToolCall $call, ToolRun $run, ToolOutcome $recorded, string $group, array $moves, array $older, Timezone $timezone, bool $tradesmanDecides = false): ToolOutcome
    {
        $tradesmanDecides = $tradesmanDecides || $this->agreement->touched($run->turn, $run->laterTools) || count(WaitingMoves::byAgreement($run->turn, $older)) !== count($older);
        [$items, $rows, $left] = $this->offers($call, $run, $moves, $timezone);
        if ($items === []) {
            $this->waiting->withdraw($run, $older);

            return $left === [] ? $recorded : $recorded->saying($recorded->text.' Přesun jsem nenavrhla žádný.'.self::left($left).self::CHOOSE);
        }
        $subject = CompanyContext::run($run->turn->companyId, fn () => app(TurnSubjects::class)->proposalSubjectOf($run->turn));
        $deferral = new Deferral($subject, sprintf(self::CARD, implode("\n", $rows)), new CommandCall(MoveAppointmentsCommand::NAME, ['items' => $items], askedDespiteAgreement: $tradesmanDecides));
        $raised = $this->proposals->raise($run->actor(), $run->approval($call, $deferral, $group));
        $cardId = RaisedProposal::id($raised);
        if ($cardId === null) {
            return $recorded->saying("{$recorded->text} Přesun termínů se nepodařilo připravit: {$raised->reason}".($older === [] ? '' : ' Dřív navržený přesun čeká beze změny.').self::CHOOSE);
        }
        // Obnovený tah mezi čekajícími najde i kartu, kterou založil před pádem: tu nestahuje.
        $this->waiting->withdraw($run, array_filter($older, fn (Proposal $card): bool => $card->id !== $cardId));

        $told = new ToolOutcome(
            $recorded->text.' Navrhla jsem přesun, zatím se nic nezměnilo a zákazníkům nic neodešlo'.($older === [] ? '' : '; nahrazuje dřívější návrh').'. '.implode(' ', $rows).self::left($left),
            actionInvocationId: $recorded->actionInvocationId,
            proposalId: $cardId,
        );

        return $this->pending($run, $told, $cardId, $tradesmanDecides, $timezone);
    }

    /**
     * Výsledek `$told` s kartou `$cardId`, která teď čeká: buď je rozhodnutí na řemeslníkovi, nebo ji po odpovědi vyřídí
     * dohoda a Bára už teď ví, komu a jaký čas napíše a kdy to odejde (`$sends` a {@see self::SENDS}).
     */
    private function pending(ToolRun $run, ToolOutcome $told, string $cardId, bool $tradesmanDecides, Timezone $timezone, string $sends = ''): ToolOutcome
    {
        if ($tradesmanDecides || $this->agreement->touched($run->turn, $run->laterTools) || ! $this->agreement->allows($run, $cardId)) {
            return $told->saying($told->text.self::CHOOSE)->waitingCard($cardId);
        }
        // V noci zprávy čekají na ráno: čas odeslání zná už zápis, stejně jako potom příkaz karty.
        $at = CompanyContext::run($run->turn->companyId, fn (): ?CarbonImmutable => MoveAppointmentsCommand::messagesAt($run->turn->companyId));
        $sends .= $at === null ? ' Po téhle odpovědi to zákazníkům podle dohody o termínech napíšu.' : ' Zákazníkům to podle dohody o termínech odejde '.SpokenTime::on($at, $timezone).', teď je mimo dobu, kdy jim píšu.';

        return $told->saying($told->text.$sends.self::SENDS.' '.sprintf(ToolOutcome::CARD_ID, $cardId));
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
            [$who, $was] = self::spoken($move, $timezone);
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

    /**
     * Zákazník se zakázkou a čas termínu slovy.
     *
     * @param  Move  $move
     * @return array{string, string}
     */
    private static function spoken(array $move, Timezone $timezone): array
    {
        return [($move['customer'] ?? 'zákazník beze jména')." ({$move['job']})", SpokenTime::of($move['start'], $timezone)];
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

        return ' Bez návrhu zůstávají, řekni mu je i s důvodem, když ho znáš: '.implode(' ', array_slice($left, 0, CalendarCollisions::MAX_LISTED)).($more > 0 ? " A ještě další, počet: {$more}." : '');
    }
}

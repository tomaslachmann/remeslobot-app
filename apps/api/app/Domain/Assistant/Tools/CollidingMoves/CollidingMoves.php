<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Travel\WindowTravel;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CalendarCollisions;
use App\Domain\Assistant\Tools\CollidingMoves\SpokenAbout\SpokenAbout;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\OfferAppointment\OfferedTimeText;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Answer;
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
 * Když jednající model sám pozná, že o termínech řemeslník něco řekl ({@see self::DECIDED}), karta nevznikne a zákazníkům
 * nic neodejde; na zbylé termíny čekající karty se dohoda už neptá ({@see CommandCall::$askedDespiteAgreement}). Jinak
 * kartu s platnou dohodou o termínech vyřídí dohoda hned při zápisu a výsledek Báře řekne, komu jaký čas napsala a komu
 * ne ({@see MoveResult}). Zákazník, o kterém řemeslník řekl něco sám (čte to nezávislé volání stranou, {@see SpokenAbout}, ne
 * pole od modelu), na kartu nejde a Bára se na něj zeptá zvlášť (zakladatel 25. 12. 2026: „Jmenovaného z návrhu vynechat
 * (Doporučeno)“); karta s ostatními pak čeká na řemeslníka. Čeká na něj i karta z tahu, který už sáhl na některý termín
 * ({@see MovesByAgreement}), a karta, která nahradila kartu z dřívějšího tahu. Z víc zápisů téže odpovědi rozhodne až poslední.
 *
 * TODO(#746): texty pro model bez evalu.
 *
 * @phpstan-type Move array{appointment_id: string, customer: string|null, job: string, entry_id: string, start: CarbonImmutable, after: CarbonImmutable}
 */
final readonly class CollidingMoves
{
    /**
     * Pole obou nástrojů zápisu: řemeslník o termínech v tom čase něco řekl sám. Pozná to jednající model z jeho slov
     * (ADR 0041) a jen zpřísňuje: s `true` přesun nevznikne vůbec. Když dá `false` neprávem, zachytí to {@see SpokenAbout}.
     */
    public const string DECIDED = 'appointments_decided';

    public const string DECIDED_DESCRIPTION = 'true, když řemeslník sám řekl, co bude s termíny v tom čase, i když jen s jedním z nich: zákazníkům to řekne sám („řeknu jim to sám“), s některým už je domluvený jinak („s Novákem jsme to dali na pátek“), chce některý přesunout nebo zrušit („Nováka zruš“), nebo jim zatím nemáš psát. Kvůli tomuhle zápisu pak zákazníkům nic nenapíšeš ani přesun nenavrhneš, výsledek ti jen řekne, kterých termínů se to týká. false, když o nich nic neřekl nebo chce, ať je přesuneš na volný čas ty.';

    /** Věta popisu obou nástrojů zápisu: co se s termíny stane a co má Bára říct. */
    public const string GUIDE = 'Termíny v tom čase se zápisem samy nepřesunou ani nezruší. Když o nich řemeslník něco řekl sám, dej '.self::DECIDED.': true a zákazníkům kvůli zápisu nic neodejde. Jinak výsledek termíny ukáže a řekne, jestli návrh nového času čeká na jeho ano, nebo už podle dohody o termínech zákazníkům odešel. Řekni řemeslníkovi, co výsledek říká; jen když návrh čeká, zeptej se, jestli to tak má zákazníkům odejít. Navržený přesun už sama nevolej.';

    /** Výsledek zápisu, u kterého o termínech rozhodl řemeslník sám. */
    public const string HIS = ' Co s nimi, řekl řemeslník sám. Kvůli tomuhle zápisu jsem jejich zákazníkům nic nenapsala. Řekni mu, kterých termínů se zápis týká. Když chtěl některý zapsat na domluvený čas, přesunout nebo zrušit, udělej to teď příslušným nástrojem; když jim to řekne sám, nic dalšího nedělej. O termínu, o kterém nic neřekl, se zeptej, co s ním.';

    /** Konec výsledku, po kterém je rozhodnutí na řemeslníkovi: karta čeká, nebo nevznikla. */
    public const string CHOOSE = ' Termíny zůstávají, jak jsou; řekni to řemeslníkovi, ať se rozhodne.';

    /** Nadpis a konec věty karty; mezi nimi je řádek na každý termín i se zněním zprávy. */
    private const string CARD = "Přesun termínů z času, který je teď zabraný:\n%s\nDomluvené termíny platí, dokud zákazník nový nepotvrdí. ".OfferedTimeText::DEADLINE_NOTE.' Můžu to poslat?';

    /** Proč zákazník, o kterém řemeslník řekl něco sám, na kartě není. */
    private const string SPOKEN = 'o tomhle zákazníkovi nebo jeho termínu řemeslník něco řekl sám, proto jsem ho z návrhu vynechala a nic mu neodešlo; zeptej se na něj zvlášť, co s ním.';

    private const string OVER_LIMIT = 'nad počet termínů, které jde navrhnout najednou.';

    public function __construct(private CalendarCollisions $collisions, private MoveOffer $offers, private Proposals $proposals, private MovesByAgreement $agreement, private WaitingMoves $waiting, private RunningOffers $running, private MoveResult $results, private SpokenAbout $about) {}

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
        $items = WaitingMoves::itemsOf($waiting);
        $colliding = [];
        foreach ($parts as $part) {
            $colliding[$part['appointment_id']] ??= [
                'appointment_id' => $part['appointment_id'], 'customer' => $part['customer'], 'job' => $part['job'],
                'entry_id' => $entryId, 'start' => CarbonImmutable::parse($part['start']), 'after' => $during->end,
            ];
        }
        $taken = array_any($items, fn (array $item): bool => WaitingMoves::within(data_get($item, 'propose.parts'), $during));
        // Chybějící pole je bezpečná strana: zákazníkům nic neodejde.
        if (($call->input[self::DECIDED] ?? null) !== false) {
            return $this->decidedByHim($call, $run, $recorded, $entryId, $colliding, $taken, $waiting, $timezone);
        }
        $group = "colliding_moves:{$entryId}";
        $raised = CompanyContext::run($run->turn->companyId, fn (): ?Proposal => Proposal::query()->where('group_key', $group)->orderByDesc('created_at')->first());
        if ($raised !== null) {
            return $this->repeated($run, $recorded, $raised, $colliding, $waiting, $timezone);
        }
        // Zápis, který se čekající karty netýká (nepadá do něj termín ani navržený čas), ji nechá být; kartu, kterou mu
        // dřívější zápis téže odpovědi nechal k rozhodnutí, ale dopočítá.
        $held = WaitingMoves::byAgreement($run->turn, $waiting);
        if ($colliding === [] && ! $taken && ($held === [] || ! $this->agreement->allows($run, self::command(WaitingMoves::itemsOf($held))))) {
            return $recorded;
        }

        return $this->replan($call, $run, $recorded, $group, [...WaitingMoves::moves($items), ...$colliding], $waiting, $timezone);
    }

    /**
     * Řemeslník o termínech v zapsaném čase řekl něco sám ({@see self::DECIDED}; zakladatel 23. 12. 2026 k „zákazníkům to
     * řeknu sám“: „Ano, doplnit před sloučením (Doporučeno)“): přesun se nenavrhne, z čekající karty jeho termíny zmizí
     * a dohoda se neptá ani na zbylé: ani teď, ani u dalšího zápisu nebo zrušení (review #2326 S1). Karta tohoto tahu,
     * o které ještě smí rozhodnout dohoda, se proto nahradí i beze změny termínů. Přání jen zpřísní, nic nepovolí.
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
     * Opakované volání téhož zápisu: kartu nezakládá, čekající ukáže i s navrženými časy a o kartě, kterou už vyřídila
     * dohoda (obnovený tah), řekne znovu, jak dopadla. Proč termín na kartu nešel, se podruhé nezjišťuje. Když předchozí běh po založení nestihl stáhnout starší karty,
     * stáhne je teď.
     *
     * @param  array<string, Move>  $colliding
     * @param  list<Proposal>  $waiting
     */
    private function repeated(ToolRun $run, ToolOutcome $recorded, Proposal $raised, array $colliding, array $waiting, Timezone $timezone): ToolOutcome
    {
        $left = self::left(array_values(array_map(
            fn (array $move): string => implode(', ', self::spoken($move, $timezone)).'.',
            array_diff_key($colliding, WaitingMoves::moves(WaitingMoves::itemsOf([$raised]))),
        )));
        if (! in_array($raised->status, ProposalStatus::open(), true)) {
            return Answer::byAgreement($raised->answer ?? [])
                ? $this->results->settled($recorded, $this->agreement->settled($run, $raised->id), $timezone, $left)
                : $recorded->saying($recorded->text.' Přesun kvůli tomuhle zápisu už jsem jednou navrhla, znovu ho nenavrhuju.');
        }
        $this->waiting->withdraw($run, array_filter($waiting, fn (Proposal $card): bool => $card->id !== $raised->id && $card->created_at <= $raised->created_at));

        return $this->results->proposedBefore($recorded, $raised, $left);
    }

    /**
     * Karta s termíny `$moves` a nově spočítanými časy místo čekajících karet `$older`. Ty se stáhnou až po založení nové,
     * aby při neúspěchu nezbyla žádná; kartu, kterou řemeslník mezitím vyřídil, stáhnout nejde a její termíny pak nová
     * podle verze přeskočí. Rozhoduje-li o některé z nahrazených karet jen řemeslník nebo čeká-li z dřívějšího tahu, platí
     * to i pro novou; stejně tak když tah sáhl na některý termín ({@see MovesByAgreement::touched()}). Koho řemeslník sám
     * zmínil ({@see SpokenAbout}), na kartu nejde a ostatní čekají na něj; ptá se na to každý zápis, u kterého dohoda psát
     * dovoluje, i když karta čeká z jiného důvodu, jen ne ten, po kterém v téže odpovědi přijde další: vynechaného by jinak
     * další zápis na kartu vrátil. Jinak kartu hned vyřídí dohoda ({@see MovesByAgreement::answer()}).
     *
     * @param  array<string, Move>  $moves
     * @param  list<Proposal>  $older
     * @param  bool  $tradesmanDecides  o termínech zápisu už řekl jednající model, že rozhoduje řemeslník: dohoda kartu nevyřídí a na jeho slova se nikdo neptá
     */
    private function replan(ToolCall $call, ToolRun $run, ToolOutcome $recorded, string $group, array $moves, array $older, Timezone $timezone, bool $tradesmanDecides = false): ToolOutcome
    {
        $asked = $tradesmanDecides || $this->agreement->touched($run->turn, $run->laterTools) || count(WaitingMoves::byAgreement($run->turn, $older)) !== count($older);
        [$items, $left] = $this->offers($call, $run, $moves, $timezone);
        $allowed = ! $tradesmanDecides && $this->agreement->allows($run, self::command($items));
        $held = $allowed && ! $asked && $this->agreement->held($run);
        // `null`, když se to nepovedlo zjistit: karta čeká celá.
        $spoken = $allowed && ! $held ? $this->about->of($run, $items, $timezone) : [];
        $about = array_intersect_key($items, array_flip($spoken ?? []));
        $items = array_values(array_diff_key($items, $about));
        $left = [...array_values(array_map(fn (array $item): string => implode(', ', WaitingMoves::appointment($item, $timezone)).': '.self::SPOKEN, $about)), ...$left];
        if ($items === []) {
            $this->waiting->withdraw($run, $older);

            return $left === [] ? $recorded : $recorded->saying($recorded->text.' Přesun jsem nenavrhla žádný.'.self::left($left).self::CHOOSE);
        }
        $asked = $asked || $spoken !== [];
        $subject = CompanyContext::run($run->turn->companyId, fn () => app(TurnSubjects::class)->proposalSubjectOf($run->turn));
        $deferral = new Deferral($subject, sprintf(self::CARD, implode("\n", array_map(fn (array $item): string => WaitingMoves::row($item, $timezone), $items))), self::command($items, $asked));
        $raised = $this->proposals->raise($run->actor(), $run->approval($call, $deferral, $group));
        $cardId = RaisedProposal::id($raised);
        if ($cardId === null) {
            return $recorded->saying("{$recorded->text} Přesun termínů se nepodařilo připravit: {$raised->reason}".($older === [] ? '' : ' Dřív navržený přesun čeká beze změny.').self::CHOOSE);
        }
        // Obnovený tah mezi čekajícími najde i kartu, kterou založil před pádem: tu nestahuje.
        $this->waiting->withdraw($run, array_filter($older, fn (Proposal $card): bool => $card->id !== $cardId));

        $card = CompanyContext::run($run->turn->companyId, fn (): Proposal => Proposal::query()->findOrFail($cardId));
        $recorded = new ToolOutcome($recorded->text, actionInvocationId: $recorded->actionInvocationId, proposalId: $cardId);

        $settled = $allowed && ! $held && ! $asked ? $this->agreement->answer($run, $cardId) : null;

        return match (true) {
            $held => $this->results->held($recorded, $card, $timezone, self::left($left)),
            $settled !== null => $this->results->settled($recorded, $settled, $timezone, self::left($left), $older !== []),
            default => $this->results->waiting($recorded, $card, $timezone, self::left($left), $older !== [], unsure: $spoken === null),
        };
    }

    /**
     * Položky karty a termíny, které na ni nejdou, s důvodem. Každý termín dostane jiný den, ať se návrhy
     * nepřekrývají. Čas na hledání cest je jeden pro celou kartu; po něm se další časy berou jen z kalendáře.
     *
     * @param  array<string, Move>  $moves
     * @return array{list<array<string, mixed>>, list<string>}
     */
    private function offers(ToolCall $call, ToolRun $run, array $moves, Timezone $timezone): array
    {
        uasort($moves, fn (array $one, array $other): int => $one['start'] <=> $other['start']);
        $lookupUntil = WindowTravel::lookupUntil();
        $items = $left = $days = [];
        foreach ($moves as $move) {
            [$who, $was] = self::spoken($move, $timezone);
            $offer = count($items) < MoveAppointmentsCommand::MAX_ITEMS ? $this->offers->of($call, $run, $move, $days, $items === [] || microtime(true) < $lookupUntil, $timezone) : self::OVER_LIMIT;
            if (is_string($offer)) {
                $left[] = "{$who}, {$was}: {$offer}";

                continue;
            }
            [$item, $start] = $offer;
            $items[] = $item;
            $days[] = (string) $timezone->localDate($start);
        }

        return [$items, $left];
    }

    /**
     * Příkaz karty s položkami `$items`; `$asked`, když o ní rozhoduje jen řemeslník.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private static function command(array $items, bool $asked = false): CommandCall
    {
        return new CommandCall(MoveAppointmentsCommand::NAME, ['items' => $items], askedDespiteAgreement: $asked);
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

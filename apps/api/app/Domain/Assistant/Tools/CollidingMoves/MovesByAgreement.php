<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\Internal\TurnSteps;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\ChangesAppointments;
use App\Domain\Assistant\Tools\InitiatesCustomerMessage;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Allowances\CustomerInformed;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;
use Closure;

/**
 * Kartu přesunů z {@see CollidingMoves} vyřídí dohoda o termínech stejně jako přesun jednoho termínu (#1611; zakladatel
 * 23. 12. 2026: „Řídí dohoda o termínech (Doporučeno)“): s platnou dohodou Bára zákazníkům napíše sama, bez ní karta čeká
 * na řemeslníka. Rozhoduje se hned při zápisu (zakladatel 24. 12. 2026: „Odeslat hned při zápisu (Doporučeno)“) a zápis
 * krátce počká, jak přesuny dopadly ({@see self::settled()}), takže jeho výsledek nese hotovou věc, ne slib; dokud dohoda
 * odpovídala až po odpovědi řemeslníkovi, Bára o zprávách mluvila v budoucím čase a ptala se na ně (živá zkouška
 * 24. 12. 2026: správně 1 ze 4).
 *
 * Dohoda kartu nevyřídí a karta čeká na řemeslníka, když:
 * - o některém zákazníkovi nebo termínu řekl něco sám: jeho slova čte nezávislé volání stranou ({@see SpokenAbout\SpokenAbout})
 *   a tenhle zákazník na kartě vůbec není;
 * - tah už před zápisem nebo v téže odpovědi sáhl na termín, sám psal zákazníkovi nebo jednal o kartě některého zákazníka
 *   ({@see self::touched()}): fakt z deníku tahu, který na modelu nestojí.
 * Při pochybnosti nic neodejde; omyl stojí jednu otázku. Co tah udělá až po zápisu, už odeslané zprávy nezastaví.
 */
final readonly class MovesByAgreement
{
    public function __construct(private CardByAgreement $cards, private TurnJournal $journal, private Proposals $proposals, private DeferredCommands $commands) {}

    /**
     * Sáhl tah na některý termín nebo zákazníka jinak než zápisem času? Zavolal nástroj termínů ({@see ChangesAppointments})
     * nebo vlastní zprávu zákazníkovi ({@see InitiatesCustomerMessage}: po „napiš jim, že se ozvu“ by týž zákazník dostal dvě
     * různé zprávy): dřív v tahu (podle rozhodnutí brány v deníku, tedy i volání, které neprošlo nebo selhalo), nebo ho
     * zavolá v téže odpovědi modelu za tímhle voláním (`$laterTools`); nebo jednal o kartě některého zákazníka
     * ({@see self::customerCards()}). Jestli šlo o termín nebo zákazníka z karty přesunů, se nezkoumá: zakázku volání model
     * mohl opsat špatně a termín pak z volání poznat nejde.
     *
     * @param  list<string>  $laterTools
     */
    public function touched(AssistantTurn $turn, array $laterTools = []): bool
    {
        $steps = $this->journal->steps($turn);
        $tools = self::tools($turn, fn (TurnTool $tool): bool => $tool instanceof ChangesAppointments || $tool instanceof InitiatesCustomerMessage);

        return array_any($tools, fn (string $tool): bool => in_array($tool, $laterTools, true) || $steps->callKeys($tool) !== [])
            || $this->customerCards($turn, $steps);
    }

    /**
     * Jednal tah o kartě některého zákazníka: založil ji, vzal zpátky, nebo na ni zapsal odpověď řemeslníka (`answer_card`)?
     * Fakt z deníku tahu, ne jméno nástroje: krok nese kartu, se kterou volání jednalo, a jestli je karta zákazníkova, říká
     * její subjekt ({@see Proposals::customerRoomsOf()}). Živá zkouška 24. 12. 2026 (B1): po „Ano, pošli jim to
     * a nepřítomnost zapiš.“ tah schválil tři čekající zprávy „ozve se vám“ a dohoda pak týmž zákazníkům poslala i nabídku
     * času. Karta přesunů sama je karta rozhovoru řemeslníka a mezi ně nepatří.
     */
    private function customerCards(AssistantTurn $turn, TurnSteps $steps): bool
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (TurnStepRecord $step): ?string => $step->proposal_id, $steps->toolResults()))));

        return $ids !== [] && CompanyContext::run($turn->companyId, fn (): bool => $this->proposals->customerRoomsOf(array_values(Proposal::query()->whereKey($ids)->get()->all())) !== []);
    }

    /**
     * Rozhodne o přesunech až další zápis téže odpovědi modelu ({@see RecordsTakenTime})? Karta do něj čeká a on její
     * termíny převezme ({@see WaitingMoves::byAgreement()}).
     */
    public function held(ToolRun $run): bool
    {
        return array_intersect(self::tools($run->turn, fn (TurnTool $tool): bool => $tool instanceof RecordsTakenTime), $run->laterTools) !== [];
    }

    /**
     * Povolí dohoda, aby Bára zákazníkům napsala sama, co provede příkaz karty `$call`? Jen čte, stejným pravidlem jako
     * odpověď dohodou ({@see AnswerCardByAgreement::grants()}: akce řekne příkaz, {@see GrantedByAgreement}; {@see CustomerInformed}: zákazníci se to dozvědí včas); ví se to už
     * před založením karty, takže u dohody „zeptej se“ se na slova řemeslníka nikdo neptá.
     */
    public function allows(ToolRun $run, CommandCall $call): bool
    {
        $command = $this->commands->find($call->name);

        return $command instanceof GrantedByAgreement
            && CompanyContext::run($run->turn->companyId, fn (): bool => AnswerCardByAgreement::grants($run->actor(), $command->grantedActions($call->input)) && app(CustomerInformed::class)->inTime($call));
    }

    /**
     * Odpověď dohody na kartu `$cardId` stejnou cestou jako u přesunu jednoho termínu ({@see CardByAgreement}): přesuny
     * a zprávy provede vykonavatel, tah na něj krátce počká a dostane kartu tak, jak dopadla ({@see self::settled()}).
     * `null`, když ji dohoda nakonec nepovolila a karta čeká na řemeslníka.
     */
    public function answer(ToolRun $run, string $cardId): ?Proposal
    {
        return $this->cards->answered($run, $cardId) ? $this->settled($run, $cardId) : null;
    }

    /**
     * Karta `$cardId`, na kterou odpověděla dohoda, po krátkém čekání na její výsledek (review #2326 kolo 8 S1). Když se ho
     * tah nedočká, je bez výsledku; ten pak spustí další tah, i když se některý přesun nepovedl.
     */
    public function settled(ToolRun $run, string $cardId): Proposal
    {
        $this->cards->await($run, $cardId);

        return CompanyContext::run($run->turn->companyId, fn (): Proposal => Proposal::query()->findOrFail($cardId));
    }

    /**
     * Jména nástrojů režimu tahu, které splní `$is`, z katalogu nástrojů. Katalog se bere až tady: nástroje zápisu na téhle
     * třídě závisí a v konstruktoru by to byl kruh.
     *
     * @param  Closure(TurnTool): bool  $is
     * @return list<string>
     */
    private static function tools(AssistantTurn $turn, Closure $is): array
    {
        return array_values(array_map(fn (TurnTool $tool): string => $tool->name(), array_filter(app(TurnTools::class)->forMode($turn->mode), $is)));
    }
}

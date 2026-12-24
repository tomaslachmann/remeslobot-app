<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Actions\Actions;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\Internal\TurnSteps;
use App\Domain\Assistant\Modes\Tradesman\Answer\AfterAnswer;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\ChangesAppointments;
use App\Domain\Assistant\Tools\InitiatesCustomerMessage;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;

/**
 * Kartu přesunů z {@see CollidingMoves} vyřídí dohoda o termínech stejně jako přesun jednoho termínu (#1611; zakladatel
 * 23. 12. 2026: „Řídí dohoda o termínech (Doporučeno)“): s platnou dohodou Bára zákazníkům napíše sama, bez ní karta čeká
 * na řemeslníka. Dohoda ale kartu nevyřizuje uprostřed tahu: rozhodne se až po odpovědi řemeslníkovi nad celým deníkem tahu
 * ({@see self::afterAnswer()}). Živá zkouška 24. 12. 2026 ukázala, že příznak od modelu jako jediná pojistka nestačí
 * („s Malou už jsem domluvený na pátek“: zápis s `false` a termín zapsaný jiným nástrojem před ním i po něm), takže
 * rozhoduje fakt z deníku: když tah kdykoli zavolal nástroj termínů ({@see ChangesAppointments}, i neúspěšně), sám psal
 * zákazníkovi ({@see InitiatesCustomerMessage}) nebo jednal o kartě některého zákazníka ({@see self::customerCards()}:
 * i když na ni jen zapsal řemeslníkovo ano), řemeslník o některém termínu nebo zákazníkovi něco řekl a karta čeká na něj
 * celá. Při pochybnosti nic neodejde; omyl stojí jednu otázku.
 *
 * Karta, která čeká z dřívějšího tahu, je řemeslníkova: po odpovědi se vyřizuje jen karta tohoto tahu a nová karta, která
 * dřívější nahradí, čeká na něj taky ({@see CollidingMoves}).
 */
final readonly class MovesByAgreement implements AfterAnswer
{
    /** Klíč odpovědi dohodou za klíčem tahu: obnovený konec tahu ji nezapíše podruhé. */
    private const string KEY = 'moves-by-agreement:';

    public function __construct(private CardByAgreement $agreement, private Actions $actions, private TurnJournal $journal, private WaitingMoves $waiting, private Proposals $proposals) {}

    /**
     * Rozhodl tah o některém termínu nebo zákazníkovi jinak než zápisem času? Zavolal nástroj termínů nebo vlastní zprávu
     * zákazníkovi: dřív v tahu (podle rozhodnutí brány v deníku, tedy i volání, které neprošlo nebo selhalo), nebo ho zavolá
     * v téže odpovědi modelu za tímhle voláním (`$laterTools`); nebo jednal o kartě některého zákazníka
     * ({@see self::customerCards()}). Jestli šlo o termín nebo zákazníka z karty přesunů, se nezkoumá: zakázku volání model
     * mohl opsat špatně a termín pak z volání poznat nejde.
     *
     * @param  list<string>  $laterTools
     */
    public function touched(AssistantTurn $turn, array $laterTools = []): bool
    {
        $steps = $this->journal->steps($turn);

        return array_any(self::appointmentTools($turn), fn (string $tool): bool => in_array($tool, $laterTools, true) || $steps->callKeys($tool) !== [])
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

    /** Povolí dohoda, aby Bára zákazníkům z karty `$card` napsala sama? Jen čte; odejde to až po odpovědi ({@see self::afterAnswer()}). */
    public function allows(ToolRun $run, string $card): bool
    {
        return $this->agreement->wouldDecide($run, $card);
    }

    /**
     * Po odpovědi řemeslníkovi: kartu přesunů, kterou tah založil a o které smí rozhodnout dohoda, dohoda vyřídí, jen když
     * tah o žádném termínu ani zákazníkovi nerozhodl jinak ({@see self::touched()}). Jinak karta čeká na řemeslníka, stejně jako když ji dohoda nepovolí. Na výsledek se
     * nečeká: když se přesun nepovede, dozví se to řemeslník jako u každé neprovedené karty.
     */
    public function afterAnswer(AssistantTurn $turn): void
    {
        $cards = WaitingMoves::byAgreement($turn, $this->waiting->of($turn));
        if ($cards === [] || $this->touched($turn)) {
            return;
        }
        $actor = app(TurnModes::class)->of($turn->mode)->actor($turn);
        foreach ($cards as $card) {
            $this->actions->run($actor, new AnswerCardByAgreement($card->id), TurnKey::ofTurn($turn->id).self::KEY.$card->id);
        }
    }

    /**
     * Jména nástrojů termínů a nástrojů, kterými tah sám píše zákazníkovi ({@see InitiatesCustomerMessage}: po „napiš jim,
     * že se ozvu“ by týž zákazník dostal dvě různé zprávy), v režimu tahu, z katalogu nástrojů. Katalog se bere až tady: nástroje zápisu na téhle třídě
     * závisí a v konstruktoru by to byl kruh.
     *
     * @return list<string>
     */
    private static function appointmentTools(AssistantTurn $turn): array
    {
        return array_values(array_map(
            fn (TurnTool $tool): string => $tool->name(),
            array_filter(app(TurnTools::class)->forMode($turn->mode), fn (TurnTool $tool): bool => $tool instanceof ChangesAppointments || $tool instanceof InitiatesCustomerMessage),
        ));
    }
}

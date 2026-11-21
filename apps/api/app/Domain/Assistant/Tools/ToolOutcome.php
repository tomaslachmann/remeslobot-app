<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Result;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;

/**
 * Výsledek volání nástroje: instruktivní text pro model, i při odmítnutí (návrh §1.3), a odkazy
 * na to, co volání v datech zanechalo. Krok tahu nese jen odkazy, text se do něj neukládá.
 */
final readonly class ToolOutcome
{
    public function __construct(
        public string $text,
        public bool $isError = false,
        public ?string $actionInvocationId = null,
        public ?string $proposalId = null,
        /**
         * Co volání doopravdy udělalo, česky pro řemeslníka, složené z výsledku akce: text zprávy
         * u „proveď a oznam“ místo shrnutí z `TurnTool::defer()`, které výsledek nezná (#345:
         * „Domluvil jsem…“ smí jen domluvený termín).
         */
        public ?string $notice = null,
        /**
         * Druh obsahu otázky řemeslníkovi, která kvůli volání čeká mimo tah: otázku srážky založí
         * konzument logu z události podržení (rozhodnutí k PR #401), na otázku z dřívějšího tahu
         * volání jen odkázalo (`waiting_for`, #397). Tah podle ní pozná, že předání není potřeba
         * ({@see TurnQuestion::askedIn()}). Krok s výsledkem ji nese.
         */
        public ?string $pendingQuestion = null,
        /**
         * Blok, který volání podává řemeslníkovi (den, volno, návštěvy…, #219). Kam ho režim
         * předá, říká režim ({@see TurnMode::handOver()}); model dostane jen text.
         */
        public ?Block $block = null,
        /**
         * Odpověď zákazníkovi, kterou volání zkontrolovalo (`reply_customer`). Nástroj ji neposílá,
         * pošle ji režim ({@see TurnMode::handOver()}).
         */
        public ?CheckedReply $reply = null,
        /**
         * Po tomhle volání tah končí a model se už nevolá. Příznak neříká, jak tah dopadl: to posoudí
         * režim ({@see TurnMode::finish()}) podle toho, co doopravdy předal, takže odmítnutá odpověď
         * neskončí jako odeslaná. Krok tahu příznak nenese: obnovený tah volání provede znovu a nástroj
         * ho složí ze stejných dat.
         */
        public bool $endsTurn = false,
        /**
         * Co se voláním doopravdy stalo u řemeslníka (#745), jméno z konstanty nástroje: bez slov
         * zákazníka, ta nesmí být oporou. Krok s výsledkem ji nese a dostane ji kontrola odpovědi.
         */
        public ?string $reachedTradesman = null,
        /**
         * Záznamy šuplíku, kterých se výsledek týká ({@see touching()}). Nástroj jen řekne, čeho se
         * dotkl; co se k tomu Báře vybaví z paměti, přiloží k výsledku jádro tahu (#902).
         *
         * @var list<RecordAddress>
         */
        public array $touched = [],
        /**
         * Šablona zprávy (jméno z registru `MessageTemplates`), kterou volání posílá zákazníkovi místo
         * odpovědi, třeba šablona předání u samotného tvrzení `handoff` (#1069). Nástroj ji neposílá,
         * pošle ji režim, který zákazníkovi odpovídá ({@see TurnMode::handOver()}), pod klíčem odvozeným
         * z klíče volání. U kteréhokoli nástroje je to odpověď tahu: druhá odpověď ani šablona zálohy po
         * ní neodejde (`ReplyCustomerTool::replied()`).
         */
        public ?string $template = null,
        /**
         * Tvrzení šablony {@see $template} ze záznamů, která ověřilo volání (šablona, kterou zákazníkovi zahajuje
         * myšlení, #227). Šablonu s nimi vykreslí a pošle režim přes `MessageTemplates::render()`; bez šablony je prázdné.
         *
         * @var list<TemplateClaim>
         */
        public array $templateClaims = [],
    ) {}

    public static function error(string $text): self
    {
        return new self($text, isError: true);
    }

    /** Chyba, po které už model nemá co zkoušet: tah jde rovnou ke konci. */
    public static function endingError(string $text): self
    {
        return new self($text, isError: true, endsTurn: true);
    }

    /** Totéž s tím, že se u řemeslníka stalo `$event`; volání, které selhalo, nedokládá nic. */
    public function reached(string $event): self
    {
        return $this->isError ? $this : new self($this->text, false, $this->actionInvocationId, $this->proposalId, $this->notice, $this->pendingQuestion, $this->block, $this->reply, $this->endsTurn, $event, $this->touched, $this->template, $this->templateClaims);
    }

    /** Totéž s tím, že se výsledek týká záznamů `$addresses` (člověk, zakázka); chyba se netýká ničeho. */
    public function touching(RecordAddress ...$addresses): self
    {
        return $this->isError ? $this : new self($this->text, false, $this->actionInvocationId, $this->proposalId, $this->notice, $this->pendingQuestion, $this->block, $this->reply, $this->endsTurn, $this->reachedTradesman, array_values($addresses), $this->template, $this->templateClaims);
    }

    /**
     * Výsledek doménové akce: chyba, když akce neprošla. Text skládá nástroj z dat výsledku,
     * ne z příznaku `replayed`, aby byl po obnově stejný.
     */
    public static function fromAction(Result $result, string $text): self
    {
        return new self($text, ! $result->ok(), $result->invocationId);
    }

    /**
     * Výsledek založení návrhu (`RaiseProposal`): `$raised` s odkazem na návrh, když vznikl, jinak
     * chyba „`$failed`: důvod“. Sdílí ho každé místo, kde z volání nástroje vzniká návrh.
     */
    public static function ofProposal(Result $result, string $raised, string $failed): self
    {
        $proposalId = RaisedProposal::id($result);

        return $proposalId !== null
            ? new self($raised, actionInvocationId: $result->invocationId, proposalId: $proposalId)
            : self::fromAction($result, "{$failed}: {$result->reason}");
    }
}

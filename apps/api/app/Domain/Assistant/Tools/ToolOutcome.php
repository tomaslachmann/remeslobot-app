<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Result;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;

/**
 * Výsledek volání nástroje: instruktivní text pro model, i při odmítnutí (návrh §1.3), a odkazy
 * na to, co volání v datech zanechalo. Krok tahu nese jen odkazy, text se do něj neukládá.
 */
final readonly class ToolOutcome
{
    /**
     * Věta s id čekající karty, které přijímají nástroje nad kartou (`withdraw_proposal`); bez slovníku mechaniky, rozhodnutí
     * zakladatele 9. 12. 2026. K výsledku ji s větou o čekajícím kroku připojí jádro tahu (`WaitingStepNote`). TODO(#746): bez evalu.
     */
    public const string CARD_ID = 'Id pro nástroje: %s (řemeslníkovi ho neříkej).';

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
         * Druh obsahu otázky řemeslníkovi, která kvůli volání čeká mimo tah: návrh řešení srážky založí
         * myšlení probuzené událostí podržení (rozhodnutí k PR #401, #352 část 4a), na otázku z dřívějšího tahu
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
         * Šablona zprávy (jméno z registru `MessageTemplates`), kterou volání posílá zákazníkovi, třeba šablona předání
         * u samotného tvrzení `handoff` (#1069), nebo šablona, kterou zákazníkovi zahajuje myšlení (`send_customer_template`,
         * #227). Nástroj ji neposílá, pošle ji režim ({@see TurnMode::handOver()}) pod klíčem odvozeným z klíče volání
         * ({@see $templateKey}). V režimu zákazník je to odpověď tahu: druhá odpověď ani šablona zálohy po ní neodejde
         * (`ReplyCustomerTool::replied()`); myšlení pošle nejvýš jednu zprávu na tah.
         */
        public ?string $template = null,
        /**
         * Tvrzení šablony {@see $template} ze záznamů, která ověřilo volání (šablona, kterou zákazníkovi zahajuje
         * myšlení, #227). Šablonu s nimi vykreslí a pošle režim přes `MessageTemplates::render()`; bez šablony je prázdné.
         *
         * @var list<TemplateClaim>
         */
        public array $templateClaims = [],
        /**
         * Klíč zprávy se šablonou {@see $template}, když ho volání určuje samo: myšlení ho skládá z klíče volání a ID
         * termínu, ať zprávu podle něj zastaví přeověření před odesláním (#227). `null` = klíč z klíče volání.
         */
        public ?string $templateKey = null,
        /**
         * Oznámení „proveď a oznam“ až po předání výsledku režimem ({@see TurnMode::handOver()}): výsledek nese zprávu
         * zákazníkovi, kterou odchozí zprávy můžou odmítnout, a řemeslník se o neodeslané nemá dozvědět jako o
         * odeslané (#227). U jiného rozhodnutí než „proveď a oznam“ příznak nic nemění.
         */
        public bool $noticeAfterHandOver = false,
        /** Oznámení řemeslníkovi, které jádro tahu založí po předání, když předání neskončilo chybou ({@see PendingNotice}). */
        public ?PendingNotice $pendingNotice = null,
        /**
         * Věta, kterou volání nechává řemeslníkovi v jeho Rozhovoru (Hlídač po stažení vlastní karty, #1171). Píše ji
         * model, nástroj ji jen podá; zapíše ji režim, který do rozhovoru sám nemluví ({@see TurnMode::handOver()}),
         * pod klíčem odvozeným z klíče volání.
         */
        public ?string $conversationNote = null,
        /**
         * Do paměti nástrojů ({@see ToolMemory}) se uloží a v dalším tahu přehraje jen vstup volání se značkou, výsledek
         * ne (#1663): součty peněz (mezi zprávami může přijít platba; `get_total`) nebo cizí text delší,
         * než paměť přehraje (`read_file`, #2284). Říká to nástroj u každého výsledku zvlášť
         * ({@see inputOnly()}); jádro se podle jména nástroje nevětví.
         */
        public bool $replaysInputOnly = false,
        /**
         * Id čekající karty, o které výsledek mluví: kartu založilo volání, nebo tatáž už čekala ({@see waitingCard()}).
         * Větu o čekajícím kroku s id k textu pro model připojí jádro tahu (`WaitingStepNote`, #1714), nástroje text neskládají.
         */
        public ?string $waitingCardId = null,
        /**
         * Druh neúspěchu chyby, kterou počítají pokusy švu odchozího textu (`OutgoingText`, #1716); krok tahu ho uloží. Bez
         * druhu se chyba počítá jako nález.
         */
        public ?AttemptFailure $failure = null,
        /**
         * Zakázka, kterou nese oznámení {@see $notice} (`NoticeType::JOB`): oznámení je pak kartou poptávky se zakázkou,
         * adresou a kontaktem (#1794, rovnou domluvený termín). Oznámení až po předání ({@see $noticeAfterHandOver})
         * ji nenese.
         */
        public ?string $noticeJobId = null,
        /**
         * Odkaz, který nese šablona {@see $template} s odkazem (`MessageTemplate::link()`), když ho volání už zná: odkaz do
         * portálu, který zákazník dostal se zprávou o nabídce (#1962). Šablonu s ním (a s tvrzeními {@see $templateClaims})
         * vykreslí režim zákazník; myšlení odkaz nezná, jeho šablony žádný nemají. Bez šablony je `null`.
         */
        public ?MessageLinkRef $templateLink = null,
        /**
         * Místnost příjemce zprávy {@see $reply}, kterou zákazníkovi zahajuje `write_customer` (#1997): v tahu řemeslníka
         * podle ní zprávu předá režim ({@see TurnMode::handOver()}); Hlídač bere místnost ze složky subjektu.
         */
        public ?string $replyRoom = null,
        /** Původ zprávy {@see $reply} do místnosti {@see $replyRoom} (`CustomerWriting::origin()`), s ní vždy. */
        public ?InitiatedBy $replyOrigin = null,
        /** Text pro model, když zprávu do {@see $replyRoom} odmítnou odchozí zprávy (`CustomerWriting::notSent()`). */
        public ?string $replyNotSent = null,
        /**
         * Výsledek je součást odpovědi tahu (otázka v odpovědi, `QuestionInAnswer`, #1717), nebo platí jen o slovech tohoto tahu (nepřijatá
         * odpověď na kartu, `answer_card`): do paměti nástrojů ({@see ToolMemory}) se neuloží, co z něj platí dál, nese záznam odpovědi v historii.
         */
        public bool $partOfAnswer = false,
        /** @var list<string> čekající karty, které výsledek řemeslníkovi předkládá vedle {@see $waitingCardId}: chyba nad kartou ({@see about()}) nebo žádost o podpis karty, která dál čeká (`answer_card`) */
        public array $presentedCardIds = [],
        /** @var list<RecordAddress> další záznamy, jejichž data výsledek nese ({@see watching()}); paměť se k nim nevybavuje */
        public array $watched = [],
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
        return $this->isError ? $this : $this->copy(reachedTradesman: $event);
    }

    /** Totéž s tím, že se výsledek týká záznamů `$addresses` (člověk, zakázka); chyba se netýká ničeho. */
    public function touching(RecordAddress ...$addresses): self
    {
        return $this->isError ? $this : $this->copy(touched: array_values($addresses));
    }

    /** @param  array<array-key, mixed>  $data  data výsledku; záznamy, které nese vložené ({@see WatchedAddresses}), snímek v paměti nástrojů zastarají stejně jako dotčené (#1717) */
    public function watching(array $data): self
    {
        return $this->isError ? $this : $this->copy(watched: WatchedAddresses::in($data));
    }

    /** Totéž s tím, že se výsledek v paměti nástrojů nepřehraje, jen vstup volání se značkou ({@see $replaysInputOnly}). */
    public function inputOnly(): self
    {
        return $this->copy(replaysInputOnly: true);
    }

    /**
     * Totéž s tím, že výsledek mluví o čekající kartě `$cardId` (id návrhu, jako v `open_proposals` a ve `withdraw_proposal`);
     * bez `$cardId` je to karta založená tímto voláním (`proposalId`). Chyba ani výsledek bez karty se nemění.
     */
    public function waitingCard(?string $cardId = null): self
    {
        $id = $cardId ?? $this->proposalId;

        return $this->isError || $id === null ? $this : $this->copy(waitingCardId: $id);
    }

    /** Totéž s tím, že výsledek je součást odpovědi tahu, nebo platí jen o slovech tohoto tahu ({@see $partOfAnswer}). */
    public function inAnswer(): self
    {
        return $this->copy(partOfAnswer: true);
    }

    /** Totéž s druhem neúspěchu `$kind` ({@see $failure}); výsledek bez chyby žádný druh nemá. */
    public function failedAs(AttemptFailure $kind): self
    {
        return $this->isError ? $this->copy(failure: $kind) : $this;
    }

    /**
     * Chyba, která se týkala čekající karty `$cardId` (odmítnutá odpověď nebo pokus o stažení): krok tahu si ji zapíše
     * jako kartu, o které Bára s řemeslníkem mluví, i když se s ní nic nestalo (`CardInReach`). Výsledek bez chyby se nemění.
     */
    public function about(string $cardId): self
    {
        return $this->isError ? $this->copy(presentedCardIds: [$cardId]) : $this;
    }

    /** Totéž s textem pro model `$text`; odkazy zůstanou (režim doplní, co sám předal, #1171). */
    public function saying(string $text): self
    {
        return $this->copy(text: $text);
    }

    /** Totéž s odloženým oznámením založeným jako návrh `$proposalId`; další už nečeká. */
    public function notified(string $proposalId): self
    {
        return $this->copy(proposalId: $proposalId, keepsPendingNotice: false);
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

    /**
     * Kopie s pojmenovanými změnami: každé pole se předá jménem, takže nové pole se při kopii neztratí (review #1270 L1).
     * Odložené oznámení zůstane, jen `$keepsPendingNotice = false` ho odebere ({@see notified()}).
     *
     * @param  list<RecordAddress>|null  $touched
     * @param  list<string>|null  $presentedCardIds
     * @param  list<RecordAddress>|null  $watched
     */
    private function copy(?string $text = null, ?string $reachedTradesman = null, ?array $touched = null, ?string $proposalId = null, bool $keepsPendingNotice = true, bool $replaysInputOnly = false, ?string $waitingCardId = null, ?AttemptFailure $failure = null, bool $partOfAnswer = false, ?array $presentedCardIds = null, ?array $watched = null): self
    {
        return new self(
            text: $text ?? $this->text,
            isError: $this->isError,
            actionInvocationId: $this->actionInvocationId,
            proposalId: $proposalId ?? $this->proposalId,
            notice: $this->notice,
            pendingQuestion: $this->pendingQuestion,
            block: $this->block,
            reply: $this->reply,
            endsTurn: $this->endsTurn,
            reachedTradesman: $reachedTradesman ?? $this->reachedTradesman,
            touched: $touched ?? $this->touched,
            template: $this->template,
            templateClaims: $this->templateClaims,
            templateKey: $this->templateKey,
            noticeAfterHandOver: $this->noticeAfterHandOver,
            pendingNotice: $keepsPendingNotice ? $this->pendingNotice : null,
            conversationNote: $this->conversationNote,
            replaysInputOnly: $replaysInputOnly || $this->replaysInputOnly,
            waitingCardId: $waitingCardId ?? $this->waitingCardId,
            failure: $failure ?? $this->failure,
            noticeJobId: $this->noticeJobId,
            templateLink: $this->templateLink,
            replyRoom: $this->replyRoom,
            replyOrigin: $this->replyOrigin,
            replyNotSent: $this->replyNotSent,
            partOfAnswer: $partOfAnswer || $this->partOfAnswer,
            presentedCardIds: $presentedCardIds ?? $this->presentedCardIds,
            watched: $watched ?? $this->watched,
        );
    }
}

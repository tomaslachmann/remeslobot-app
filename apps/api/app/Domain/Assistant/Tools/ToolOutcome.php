<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Result;
use App\Domain\Assistant\Outcome\OutcomeMemory;
use App\Domain\Assistant\Outcome\ToolCards;
use App\Domain\Assistant\Outcome\ToolHandover;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Actions\RaisedProposal;

/**
 * Výsledek volání nástroje: instruktivní text pro model, i při odmítnutí (návrh §1.3), a odkazy
 * na to, co volání v datech zanechalo. Krok tahu nese jen odkazy, text se do něj neukládá.
 */
final class ToolOutcome
{
    /**
     * Věta s id čekající karty, které přijímají nástroje nad kartou (`withdraw_proposal`); bez slovníku mechaniky, rozhodnutí
     * zakladatele 9. 12. 2026. K výsledku ji s větou o čekajícím kroku připojí jádro tahu (`WaitingStepNote`). TODO(#746): bez evalu.
     */
    public const string CARD_ID = 'Id pro nástroje: %s (řemeslníkovi ho neříkej).';

    /** Druh chyby pro počítání pokusů odchozího textu. */
    public private(set) ?AttemptFailure $failure = null;

    /** Podklady pro paměť nástrojů a vybavení vzpomínek. */
    public private(set) OutcomeMemory $memory;

    public function __construct(
        public private(set) string $text,
        public readonly bool $isError = false,
        public readonly ?string $actionInvocationId = null,
        public private(set) ?string $proposalId = null,
        public private(set) bool $endsTurn = false,
        public private(set) ?ToolNotice $notice = null,
        public private(set) ?PendingNotice $pendingNotice = null,
        public private(set) ToolHandover $handover = new ToolHandover,
        public private(set) ToolCards $cards = new ToolCards,
        /** Co se u řemeslníka stalo, bez slov zákazníka. */
        public private(set) ?string $reachedTradesman = null,
    ) {
        $this->memory = new OutcomeMemory;
    }

    public static function error(string $text): self
    {
        return new self($text, isError: true);
    }

    /** Chyba, po které už model nemá co zkoušet: tah jde rovnou ke konci. */
    public static function endingError(string $text): self
    {
        return new self($text, isError: true, endsTurn: true);
    }

    /** Totéž s tím, že tah po něm končí: model už další volání nedostane. */
    public function endingTurn(): self
    {
        $copy = clone $this;
        $copy->endsTurn = true;

        return $copy;
    }

    /** Totéž s tím, že se u řemeslníka stalo `$event`; volání, které selhalo, nedokládá nic. */
    public function reached(string $event): self
    {
        if ($this->isError) {
            return $this;
        }
        $copy = clone $this;
        $copy->reachedTradesman = $event;

        return $copy;
    }

    /** Totéž s tím, že se výsledek týká záznamů `$addresses` (člověk, zakázka); chyba se netýká ničeho. */
    public function touching(RecordAddress ...$addresses): self
    {
        return $this->isError ? $this : $this->withMemory($this->memory->touching(array_values($addresses)));
    }

    /** @param  array<array-key, mixed>  $data  data výsledku; záznamy, které nese vložené ({@see WatchedAddresses}), snímek v paměti nástrojů zastarají stejně jako dotčené (#1717) */
    public function watching(array $data): self
    {
        return $this->isError ? $this : $this->withMemory($this->memory->watching(WatchedAddresses::in($data)));
    }

    /** Totéž s tím, že se výsledek v paměti nástrojů nepřehraje, jen vstup volání se značkou ({@see OutcomeMemory::$replaysInputOnly}). */
    public function inputOnly(): self
    {
        return $this->withMemory($this->memory->inputOnly());
    }

    /**
     * Totéž s tím, že výsledek mluví o čekající kartě `$cardId` (id návrhu, jako v `open_proposals` a ve `withdraw_proposal`);
     * bez `$cardId` je to karta založená tímto voláním (`proposalId`). Chyba ani výsledek bez karty se nemění.
     */
    public function waitingCard(?string $cardId = null): self
    {
        $id = $cardId ?? $this->proposalId;

        if ($this->isError || $id === null) {
            return $this;
        }
        $copy = clone $this;
        $copy->cards = $this->cards->waiting($id);

        return $copy;
    }

    /** Totéž s tím, že výsledek je součást odpovědi tahu, nebo platí jen o slovech tohoto tahu ({@see OutcomeMemory::$partOfAnswer}). */
    public function inAnswer(): self
    {
        return $this->withMemory($this->memory->inAnswer());
    }

    private function withMemory(OutcomeMemory $memory): self
    {
        $copy = clone $this;
        $copy->memory = $memory;

        return $copy;
    }

    /** Totéž s druhem neúspěchu `$kind` ({@see $failure}); výsledek bez chyby žádný druh nemá. */
    public function failedAs(AttemptFailure $kind): self
    {
        if (! $this->isError) {
            return $this;
        }
        $copy = clone $this;
        $copy->failure = $kind;

        return $copy;
    }

    /**
     * Chyba, která se týkala čekající karty `$cardId` (odmítnutá odpověď nebo pokus o stažení): krok tahu si ji zapíše
     * jako kartu, o které Bára s řemeslníkem mluví, i když se s ní nic nestalo (`CardInReach`). Výsledek bez chyby se nemění.
     */
    public function about(string $cardId): self
    {
        if (! $this->isError) {
            return $this;
        }
        $copy = clone $this;
        $copy->cards = $this->cards->about($cardId);

        return $copy;
    }

    /** Totéž s textem pro model `$text`; odkazy zůstanou (režim doplní, co sám předal, #1171). */
    public function saying(string $text): self
    {
        $copy = clone $this;
        $copy->text = $text;

        return $copy;
    }

    /** Totéž s odloženým oznámením založeným jako návrh `$proposalId`; další už nečeká. */
    public function notified(string $proposalId): self
    {
        $copy = clone $this;
        $copy->proposalId = $proposalId;
        $copy->pendingNotice = null;

        return $copy;
    }

    /** Rozhodnutí „proveď a oznam“ nahrazuje kartu nástroje oznámením, případně odloženým. */
    public function withNotification(?string $proposalId, ?PendingNotice $pending): self
    {
        $copy = clone $this;
        $copy->proposalId = $proposalId;
        $copy->notice = null;
        $copy->pendingNotice = $pending;
        $copy->cards = new ToolCards(pendingQuestion: $this->cards->pendingQuestion);
        $copy->handover = $this->handover->withoutDestination();

        return $copy;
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

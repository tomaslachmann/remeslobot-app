<?php

namespace App\Domain\Assistant\Subjects\DrawerSearch;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\ContextAnnotations;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Modes\DrawerSearch\Status\DrawerSearchStatusStream;
use App\Domain\Assistant\Outgoing\SearchAnswer\SearchAnswerChannel;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;

/**
 * Navazuje tah hledání na dřívější odpověď ve vlákně (#1734)? Jediné místo toho pravidla: kanál věty
 * ({@see SearchAnswerChannel}) podle něj pouští kontrolu a režim ({@see DrawerSearchStatusStream}) podle něj nezapíše
 * stav ani závěrečný text, které by kontrolu obešly. Z historie vlákna může Bára zopakovat dřívější číslo bez nového čtení.
 *
 * Rozhoduje, co tah opravdu dostal: rozhovor posledního uloženého kroku ({@see TurnRestore::prompt()}) nese historii
 * ({@see ContextAnnotations}). Před prvním uloženým krokem (proud prvního volání) rozhovor obnovit nejde; tehdy
 * rozhoduje historie, ze které se rozhovor právě složil ({@see DrawerSearchTurnSubject::describe()}). Uložený krok,
 * jehož rozhovor nejde obnovit, se bere jako navazující (raději kontrola navíc než bez ní).
 */
final readonly class DrawerSearchFollowUp
{
    public function __construct(private TurnJournal $journal) {}

    public function of(AssistantTurn $turn): bool
    {
        if ($this->journal->steps($turn)->lastReply() === null) {
            return CompanyContext::run($turn->companyId, fn (): bool => UserContext::run($turn->subjectId, fn (): bool => DrawerSearchThread::history($turn, $turn->lastInput()) !== []));
        }
        // Obnova se bere z kontejneru až tady: závisí na nástrojích a ty přes režimy zpátky na tomhle pravidle.
        $prompt = app(TurnRestore::class)->prompt($turn);

        return $prompt === null || ContextAnnotations::from($prompt)?->includesSearchHistory !== false;
    }
}

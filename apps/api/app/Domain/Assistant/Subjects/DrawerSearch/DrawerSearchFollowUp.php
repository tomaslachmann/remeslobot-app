<?php

namespace App\Domain\Assistant\Subjects\DrawerSearch;

use App\Domain\Assistant\Context\ContextAnnotations;
use App\Domain\Assistant\Internal\RestoredTurn;
use App\Domain\Assistant\Modes\DrawerSearch\Status\DrawerSearchStatusStream;
use App\Domain\Assistant\Outgoing\SearchAnswer\SearchAnswerChannel;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;

/**
 * Navazuje tah hledání na dřívější odpověď ve vlákně (#1734)? Jediné místo toho pravidla: kanál věty
 * ({@see SearchAnswerChannel}) podle něj pouští kontrolu a režim ({@see DrawerSearchStatusStream}) podle něj nezapíše
 * stav ani závěrečný text, které by kontrolu obešly. Z historie vlákna může Bára zopakovat dřívější číslo bez nového čtení.
 *
 * Rozhoduje, co tah opravdu dostal: rozhovor posledního uloženého kroku ({@see RestoredTurn::prompt()}) nese historii
 * ({@see ContextAnnotations}). Před prvním uloženým krokem (proud prvního volání) rozhovor obnovit nejde; tehdy
 * rozhoduje historie, ze které se rozhovor právě složil ({@see DrawerSearchTurnSubject::describe()}). Uložený krok,
 * jehož rozhovor nejde obnovit nebo nemá anotace, se bere jako navazující (raději kontrola navíc než bez ní).
 */
final readonly class DrawerSearchFollowUp
{
    public function of(RestoredTurn $restored): bool
    {
        $turn = $restored->turn;
        if ($restored->steps()->lastReply() === null) {
            return CompanyContext::run($turn->companyId, fn (): bool => UserContext::run($turn->subjectId, fn (): bool => DrawerSearchThread::history($turn, $turn->lastInput()) !== []));
        }
        $prompt = $restored->prompt();
        $annotations = $prompt === null ? null : ContextAnnotations::from($prompt);

        return $annotations === null || in_array(DrawerSearchThread::KEY, $annotations->subjectParts, true);
    }
}

<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;

/**
 * Zpráva řemeslníkovi (oznámení) z volání nástroje: co parťák udělal („proveď a oznam“, nová
 * poptávka, #445), nebo že se zákazník znovu ozval (`waiting_for`, #397). Jediné místo, kde ji tah
 * zakládá. Předání nahradí jen odkaz `waiting_for`, ne zpráva sama. Subjekt je daný, jinak subjekt tahu.
 * Klíč je odvozený z klíče volání ({@see TurnKey::notice()}), takže obnovený tah ji nezaloží
 * podruhé; když ji založit nejde, tah spadne a obnoví se (akce se znovu neprovede).
 */
final readonly class TurnNotice
{
    public function __construct(
        private Proposals $proposals,
        private TurnSubjects $subjects,
    ) {}

    /** Založí zprávu s textem `$text` a vrátí ID návrhu. `$what` pojmenuje zprávu v chybě. */
    public function tell(ToolCall $call, ToolRun $run, string $text, string $what, ?SubjectRef $subject = null): string
    {
        $key = TurnKey::notice($run->idempotencyKey);
        $subject ??= $this->subjects->proposalSubjectOf($run->turn);
        $result = $this->proposals->raise($run->actor(), $run->proposal($call, NoticeType::NAME, $subject, ['text' => $text], $key));

        return RaisedProposal::require($result, "{$what} ({$key})");
    }
}

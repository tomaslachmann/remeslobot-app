<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Actions;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;

/**
 * Zpráva řemeslníkovi (oznámení) z volání nástroje: co parťák udělal („proveď a oznam“, nová
 * poptávka, #445), nebo že se zákazník znovu ozval (`waiting_for`, #397). Jediné místo, kde ji tah
 * zakládá. Předání nahradí jen odkaz `waiting_for`, ne zpráva sama. Subjekt je daný, jinak subjekt tahu.
 * Klíč je odvozený z klíče volání ({@see TurnKey::notice()}), takže obnovený tah ji nezaloží
 * podruhé; když ji založit nejde, tah spadne a obnoví se (akce se znovu neprovede). Zprávu, která
 * pod klíčem už je, obnova vezme bez porovnání textu: text skládá nástroj z dat, která se mezitím
 * mohla změnit, a klíč patří jen tomuto volání (`Actions::completed`).
 */
final readonly class TurnNotice
{
    public function __construct(
        private Proposals $proposals,
        private TurnSubjects $subjects,
        private Actions $actions,
    ) {}

    /**
     * Založí zprávu s textem `$text` a vrátí ID návrhu. `$what` pojmenuje zprávu v chybě.
     * `$customerInputId` je zpráva zákazníka, o které oznámení je: karta pak řekne kdo a co (#856).
     */
    public function tell(ToolCall $call, ToolRun $run, string $text, string $what, ?SubjectRef $subject = null, ?string $customerInputId = null): string
    {
        $key = TurnKey::notice($run->idempotencyKey);
        $done = $this->actions->completed($run->actor(), RaiseProposal::class, $key);
        if ($done !== null) {
            return RaisedProposal::require($done, "{$what} ({$key})");
        }
        $subject ??= $this->subjects->proposalSubjectOf($run->turn);
        $payload = ['text' => $text, ...($customerInputId === null ? [] : [NoticeType::CUSTOMER_INPUT => $customerInputId])];
        $result = $this->proposals->raise($run->actor(), $run->proposal($call, NoticeType::NAME, $subject, $payload, $key));

        return RaisedProposal::require($result, "{$what} ({$key})");
    }
}

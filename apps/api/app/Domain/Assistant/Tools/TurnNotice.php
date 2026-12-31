<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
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
     * Založí zprávu s textem `$text` o `$about` a vrátí ID návrhu. `$what` pojmenuje zprávu v chybě.
     * `$customerInputId` je zpráva zákazníka, o které oznámení je: karta pak řekne kdo a co (#856). `$jobId` je zakázka,
     * kterou oznámení nese: je pak kartou poptávky té zakázky ({@see NoticeType::JOB}, #1794).
     */
    public function tell(ToolCall $call, ToolRun $run, string $text, string $what, About $about, ?SubjectRef $subject = null, ?string $customerInputId = null, ?string $jobId = null): string
    {
        $key = TurnKey::notice($run->idempotencyKey);
        $done = $this->actions->completed($run->actor(), RaiseProposal::class, $key);
        if ($done !== null) {
            return RaisedProposal::require($done, "{$what} ({$key})");
        }
        $subject ??= $this->subjects->proposalSubjectOf($run->turn);
        $payload = ['text' => $text, ...($customerInputId === null ? [] : [NoticeType::CUSTOMER_INPUT => $customerInputId]), ...($jobId === null ? [] : [NoticeType::JOB => $jobId])];
        $result = $this->proposals->raise($run->actor(), $run->proposal($call, NoticeType::NAME, $subject, $payload, $key, about: $about));

        return RaisedProposal::require($result, "{$what} ({$key})");
    }

    /**
     * Oznámení s textem `$text` nad subjektem tahu, které stejné čekající nezaloží podruhé (#1157): klíč skupiny
     * je otisk druhu, subjektu a přesného znění ({@see RaiseProposal::groupKey()}), stejné čekající oznámení
     * akce odmítne jako {@see RaiseProposal::ALREADY_PENDING}. Vrátí výsledek akce; co z něj řekne modelu,
     * rozhodne nástroj. Obnovený tah dostane výsledek pod klíčem volání.
     */
    public function tellOnce(ToolCall $call, ToolRun $run, string $text, About $about): Result
    {
        $key = TurnKey::notice($run->idempotencyKey);
        $done = $this->actions->completed($run->actor(), RaiseProposal::class, $key);
        if ($done !== null) {
            return $done;
        }
        $subject = $this->subjects->proposalSubjectOf($run->turn);
        $groupKey = RaiseProposal::groupKey(NoticeType::NAME, $subject, $text);

        return $this->proposals->raise($run->actor(), $run->proposal($call, NoticeType::NAME, $subject, ['text' => $text], $key, groupKey: $groupKey, about: $about));
    }
}

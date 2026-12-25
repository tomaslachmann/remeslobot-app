<?php

namespace App\Domain\Proposals\Types\Approval;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\CarriesMessageText;
use App\Domain\Proposals\Commands\DecisionWords;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\DescribesDecision;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Commands\ReportsUnseen;
use App\Domain\Proposals\Commands\UndoesOnRefusal;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\Approval\Morning\MorningChoice;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\WithdrawnBy;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * Slova rozhodnutí o schválení ({@see ApprovalType}): text karty, rozhodnutí řemeslníka jako jeho
 * zpráva a oznámení parťákovi (#761, zakladatel 8. 11. 2026: „Ano, pokračovat“).
 */
final readonly class ApprovalWords
{
    /**
     * Souhlas, jehož zpráva zákazníkovi ještě čeká na okno zpráv: kdy odejde. Jedno znění pro noc i okno přes den
     * (sobota 10:00 → pondělí 8:00), proto ne „na ráno“ (review #1865 L6, návrh ke schválení zakladatelem).
     */
    public const string WAITING = 'Schváleno: zpráva zákazníkovi čeká a odejde %s.';

    /**
     * Začátek odpovědi na kartu, kterou místo řemeslníka vyřídila dohoda ({@see Answer::byAgreement()}): není to jeho
     * schválení, a tak to výsledek od systému ani historie karet neříkají. Živá zkouška #2326 24. 12. 2026: po „Ne, ještě jim
     * nic nepiš.“ Bára z „Schváleno, je to hotové.“ u takové karty vyvodila „Zprávy o přesunu jsi ale už schválil dřív“.
     * Jedno místo pro všechny karty schválení (faktura, termín, přesuny).
     */
    public const string BY_AGREEMENT = 'Rozhodla jsi o tom sama podle vaší dohody, řemeslník to neschvaloval.';

    public function __construct(private DeferredCommands $commands, private Steps $steps, private WithdrawnBy $withdrawnBy, private Actions $actions) {}

    /** Text karty, jak ho řemeslník viděl; karta bez textu znění nemá. */
    public function spokenQuestion(Proposal $proposal): ?string
    {
        $text = $proposal->payload['text'] ?? null;

        return is_string($text) ? $text : null;
    }

    /**
     * Znění zprávy zákazníkovi, když ho příkaz karty nese ({@see CarriesMessageText}, #1978): Bára ho má jako data karty,
     * i když věta nad kartou znění neopakuje. Obsah, který dnešní tvar nepřečte, nic.
     *
     * @param  array{DeferredCommand, CommandCall}|null  $stored  příkaz karty a jeho volání
     */
    public function messageText(?array $stored): ?string
    {
        return $stored !== null && $stored[0] instanceof CarriesMessageText ? $stored[0]->messageText($stored[1]->input) : null;
    }

    /**
     * Jak rozhodnutí dopadlo, jako by to napsal, bez mužského rodu: může to psát i řemeslnice. Ťuknutí
     * na zrušení je jeho rozhodnutí. Karta, o které nerozhodl (Bára si ji vzala zpět, #762, nebo se
     * zavřela sama), jeho zprávou není a tah nespustí. Souhlas, který zapsala dohoda, jeho slovy psaný není
     * ({@see self::BY_AGREEMENT}).
     *
     * @param  CarbonImmutable|null  $waitsUntil  do kdy zpráva souhlasu s „Ráno v …“ ještě čeká ({@see MorningChoice::waitingUntil()})
     * @param  DeferredCommand|null  $command  příkaz karty; null, když ho dnešní tvar obsahu nepřečte
     */
    public function spokenAnswer(Proposal $proposal, ?CarbonImmutable $waitsUntil, ?DeferredCommand $command = null): ?string
    {
        return match ($proposal->outcome) {
            SettlementOutcome::Approved => $this->approved($proposal, $waitsUntil, $command),
            SettlementOutcome::Failed => $this->notDone($proposal),
            SettlementOutcome::Declined => $this->refused($proposal, 'Nechci to.', $command),
            SettlementOutcome::Withdrawn => $this->withdrawnBy->person($proposal->id) === null ? null : $this->refused($proposal, 'Zrušeno, už to nechci.', $command),
            default => null,
        };
    }

    /**
     * Souhlas s „Ráno v …“, jehož zpráva zákazníkovi ještě čeká, řekne pravdu, kdy odejde (#465, hlášení po
     * pravdě #707): Bára pak neřekne, že zpráva odešla. Čas je fakt z fronty (`held_until`).
     *
     * TODO(#746): eval, že Bára po souhlasu na ráno neříká, že zpráva už odešla.
     */
    private function approved(Proposal $proposal, ?CarbonImmutable $waits, ?DeferredCommand $command): string
    {
        $agreed = Answer::byAgreement($proposal->answer ?? []);
        if ($waits !== null) {
            $at = SpokenTime::on($waits, Company::query()->findOrFail($proposal->company_id)->timezone);

            return $agreed ? self::BY_AGREEMENT." Zpráva zákazníkovi čeká a odejde {$at}." : sprintf(self::WAITING, $at);
        }
        $note = $command instanceof ReportsOutcome ? $this->outcomeNote($proposal, $command) : null;
        $done = $agreed ? self::BY_AGREEMENT.' Je to hotové.' : 'Schváleno, je to hotové.';

        return $note === null ? $done : "{$done} {$note}";
    }

    /**
     * Fakt z výsledku provedení ({@see ReportsOutcome}, #1113): výsledek je v záznamu příkazu, na který odkazuje krok
     * „udělal“ k návrhu. Ten exekutor zapíše jen u úspěšného provedení (`Settlement::stepKind`), neprovedený příkaz
     * má krok „zahodil“ a nic nedodá; stejně tak příkaz bez záznamu. Kartu, kterou vyřídila dohoda, řemeslník neviděl:
     * za fakt přijde i to, na co ho upozorňovala ({@see ReportsUnseen}).
     */
    private function outcomeNote(Proposal $proposal, ReportsOutcome $command): ?string
    {
        $invocationId = $this->steps->log()->whereKey($this->steps->ofProposal($proposal->id))->value('action_invocation_id');
        $result = is_string($invocationId) ? $this->actions->outcomeOf(Actor::system($proposal->company_id), $invocationId) : null;

        if ($result === null) {
            return null;
        }
        $unseen = $command instanceof ReportsUnseen && Answer::byAgreement($proposal->answer ?? []) ? $command->unseenNote($result) : null;

        return implode(' ', array_filter([$command->outcomeNote($result), $unseen], is_string(...))) ?: null;
    }

    /** Odmítnutí slovy `$words` a za nimi, co se s ním vrátilo a co platí ({@see UndoesOnRefusal}), ze záznamu akce v kroku „zahodil“. */
    private function refused(Proposal $proposal, string $words, ?DeferredCommand $command): string
    {
        $invocationId = $command instanceof UndoesOnRefusal
            ? $this->steps->log(StepKind::Discarded)->where('proposal_id', $proposal->id)->value('action_invocation_id') : null;
        $result = is_string($invocationId) ? $this->actions->outcomeOf(Actor::system($proposal->company_id), $invocationId) : null;
        $note = $command instanceof UndoesOnRefusal && $result !== null ? $command->refusalNote($result) : null;

        return $note === null ? $words : "{$words} {$note}";
    }

    /**
     * Čeho se karta týká, říká příkaz; volný text karty ani chyby do věty nepatří.
     *
     * @param  CommandCall|null  $call  příkaz z obsahu; null, když ho dnešní tvar nepřečte
     */
    public function colleagueNotice(Proposal $proposal, string $colleague, ?CommandCall $call): ?string
    {
        $words = $this->decisionWords($proposal, $call);

        return match ($proposal->outcome) {
            SettlementOutcome::Approved => "{$words->thing} má {$colleague} {$words->approved}.",
            SettlementOutcome::Failed => "{$words->thing} má {$colleague} {$words->approved}, ale {$words->failed}.",
            SettlementOutcome::Declined => "{$words->thing} má {$colleague} {$words->declined}.",
            SettlementOutcome::Withdrawn => "{$words->thing} má {$colleague} {$words->withdrawn}.",
            SettlementOutcome::Answered, null => null,
        };
    }

    /** Obsah, který dnešní tvar nepřečte, větu o selhání vzít nesmí: řekne se obecně. */
    private function decisionWords(Proposal $proposal, ?CommandCall $call): DecisionWords
    {
        $command = $call === null ? null : $this->commands->find($call->name);

        return $command instanceof DescribesDecision
            ? $command->decisionWords(new SubjectRef($proposal->subject_type, $proposal->subject_id))
            : DecisionWords::general();
    }

    /**
     * Důvod skládá modul příkazu jako fakt. Záznam se váže k řemeslníkovu rozhodnutí a důvod
     * popisuje jeho výsledek. Konflikt verze má jen technickou zprávu s názvem třídy a ID, a
     * ta do rozhovoru nepatří. Důvod je proto věcná věta bez pokynu (#780): věta za dvojtečkou
     * se čte jako výsledek řemeslníkova rozhodnutí.
     */
    private function notDone(Proposal $proposal): string
    {
        $reason = FailedSteps::reason($this->steps->discardedResult($proposal->id));

        $failed = Answer::byAgreement($proposal->answer ?? []) ? self::BY_AGREEMENT.' Nešlo to' : 'Schváleno, ale nešlo to';

        return $reason !== null ? "{$failed}: {$reason}" : "{$failed}.";
    }
}

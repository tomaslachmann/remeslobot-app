<?php

namespace App\Domain\Assistant\Tools\TextQuestion;

use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContent;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;

/**
 * Jedno rozhodnutí, jedna karta (#1181, návrh #1196): k jednomu tématu rozhodnutí ({@see DecisionTopic}) čeká
 * u subjektu tahu nejvýš jedna karta, ať ji založil kterýkoli tah nebo nástroj (karta termínu z podržení, předání
 * z tvrzení, otázka). Platí stejně pro tah zákazníka i pro Hlídače. Téma nové otázky určil model, téma čekající
 * karty říká její obsah ({@see QuestionContent::decisionTopic()}); text kód neporovnává (ADR 0041). Jiné téma
 * projde. Pojistka `group_key` (#226) dál hlídá stejné znění bez tématu.
 *
 * Druhé volání bez nové informace nic nezaloží a model dostane ID čekající karty; jako odkaz `waiting_for` se
 * počítá za otázku, která je u řemeslníka ({@see ToolOutcome::$pendingQuestion}), takže předání nevznikne.
 * S novou informací kartu nahradí odkaz `replaces` ({@see TurnQuestion}); nahrazovaná karta se proto nepočítá.
 * Karty ze spojených míst počítají také ({@see PendingProposals::ofMerged()}).
 *
 * TODO(#1200): karta zatím nenese zakázku, takže „stejná zakázka“ je subjekt tahu (místnost zákazníka); až karty
 * dostanou `job_id`, klíč bude zakázka a téma.
 */
final readonly class OneCardPerTopic
{
    /** Pro model, když k tématu už karta čeká; `%s` je ID karty, druhé `%s` její znění (nebo nic). */
    public const string ALREADY_DECIDING = 'K tomuhle tématu už u řemeslníka čeká karta (id %s%s). Druhou nezakládej, odpověď přijde z ní.';

    /** Rada k {@see self::ALREADY_DECIDING} jen v režimu, který čekající otázky vidí a smí je nahradit. */
    public const string REPLACES_HINT = ' Když zákazník k téže věci přinesl něco nového a karta má v pending_questions replaceable, nahraď ji přes replaces.';

    public function __construct(
        private TurnSubjects $subjects,
        private PendingProposals $pending,
        private QuestionContents $contents,
        private ProposalWording $wording,
        private TurnModes $modes,
    ) {}

    /**
     * Výsledek pro model s čekající kartou tématu obsahu `$content`, nebo `null`, když otázka smí vzniknout
     * (obsah téma nemá, nebo k němu nic nečeká). Karta `$replaces` se nepočítá: tu otázka nahrazuje.
     *
     * @param  array<string, mixed>  $content
     */
    public function refusal(ToolRun $run, array $content, ?string $replaces): ?ToolOutcome
    {
        $topic = DecisionTopic::of($content);
        $card = $topic === null ? null : $this->pendingOf($run, $topic, $replaces === null ? null : strtolower($replaces));
        if ($card === null) {
            return null;
        }

        $wording = CompanyContext::run($run->turn->companyId, fn () => $this->wording->of($card));
        $hint = $this->modes->of($run->turn->mode)->seesPendingQuestions() ? self::REPLACES_HINT : '';
        $kind = $card->payload['kind'] ?? null;

        return new ToolOutcome(sprintf(self::ALREADY_DECIDING, $card->id, $wording === null ? '' : ': '.$wording).$hint, pendingQuestion: is_string($kind) ? $kind : null);
    }

    /** Nejstarší čekající karta subjektu tahu s tématem `$topic`, mimo `$replaced`. */
    private function pendingOf(ToolRun $run, string $topic, ?string $replaced): ?Proposal
    {
        $subject = $this->subjects->proposalSubjectOf($run->turn);

        return CompanyContext::run($run->turn->companyId, function () use ($subject, $topic, $replaced): ?Proposal {
            foreach ($this->pending->ofMerged($subject, QuestionType::NAME) as $card) {
                if ($card->id !== $replaced && $this->contents->tryOf($card->payload)?->decisionTopic($card->payload) === $topic) {
                    return $card;
                }
            }

            return null;
        });
    }
}

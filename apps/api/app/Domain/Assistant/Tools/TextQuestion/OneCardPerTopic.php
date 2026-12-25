<?php

namespace App\Domain\Assistant\Tools\TextQuestion;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\FollowUp\AnsweredRequest;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Outcome\ToolCards;
use App\Domain\Assistant\Subjects\PendingQuestions;
use App\Domain\Assistant\Subjects\TopicCards;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContent;
use App\Support\Tenancy\CompanyContext;

/**
 * Jedno rozhodnutí, jedna karta (#1181, návrh #1196): k jednomu tématu rozhodnutí ({@see DecisionTopic}) čeká
 * u subjektu tahu nejvýš jedna karta, ať ji založil kterýkoli tah nebo nástroj (karta termínu z podržení, předání
 * z tvrzení, otázka). Platí stejně pro tah zákazníka i pro Hlídače. Téma nové otázky určil model, téma čekající
 * karty říká její obsah ({@see QuestionContent::decisionTopic()}); text kód neporovnává (ADR 0041). Jiné téma
 * projde. Pojistka `group_key` (#226) dál hlídá stejné znění bez tématu. Čekající kartu hledá {@see TopicCards}.
 *
 * Druhé volání bez nové informace nic nezaloží a model dostane ID čekající karty; počítá se za otázku, která je
 * u řemeslníka (`ToolOutcome::$cards->pendingQuestion`), takže předání nevznikne. Kartu, kterou tah smí nahradit,
 * nahradí s novou informací odkaz `replaces` ({@see TurnQuestion}); nahrazovaná karta se proto nepočítá. Kartu,
 * kterou nahradit nejde (termín), dostane řemeslník s oznámením, že zákazník píše znovu ({@see TurnQuestion::waiting()}),
 * ať se nová informace neztratí; jen v režimu, který čekající otázky vidí (Hlídač zákazníka nezastupuje).
 * Otázka, kterou volání tahu zajistilo mimo tah a která ještě nemusí existovat (návrh řešení srážky z myšlení po
 * podržení), se počítá také ({@see TopicCards::securedInTurn()}).
 *
 * Totéž platí pro žádost, na kterou řemeslník už odpověděl a zpráva s odpovědí čeká na jeho souhlas ({@see AnsweredRequest::of()},
 * #1819): model dostane fakt, že odpověděl, a řemeslník oznámení. Shoda musí být přesná včetně verze nabídky, jinak otázka vznikne; otázka bez nabídky je proto vždy nová.
 *
 * TODO(#1200): karta zatím nenese zakázku, takže „stejná zakázka“ je subjekt tahu (místnost zákazníka); až karty
 * dostanou `job_id`, klíč bude zakázka a téma. Kontrola a založení nejsou pod jedním zámkem: tahy jedné místnosti
 * řadí `SubjectLock`, ale spojená místa mají vlastní zámek, takže dva souběžné tahy nad spojenými místy můžou
 * založit dvě karty téhož tématu. Klíč zakázky (#1200) okraj odstraní, do té doby se nechává.
 */
final readonly class OneCardPerTopic
{
    /** Pro model, když k tématu už karta čeká; `%s` je ID karty, druhé `%s` její znění (nebo nic). */
    public const string ALREADY_DECIDING = 'K tomuhle tématu už u řemeslníka čeká karta (id %s%s). Druhou nezakládej, odpověď přijde z ní.';

    /** Pro model, když otázku k tématu už v tahu zajistilo jiné volání a karta ještě nevznikla (návrh řešení srážky z myšlení). */
    public const string ASKED_IN_TURN = 'K tomuhle tématu už řemeslník z tohoto tahu otázku dostane. Druhou nezakládej, odpověď přijde z ní.';

    /** Pro model, když řemeslník na tutéž žádost už odpověděl a zpráva s odpovědí čeká na jeho souhlas. TODO(#746): bez evalu. */
    public const string ALREADY_ANSWERED = AnsweredRequest::FACT.' Nová otázka nevznikla.';

    /** Rada k {@see self::ALREADY_DECIDING} jen u karty, kterou tah vidí a smí nahradit (`replaceable`). */
    public const string REPLACES_HINT = ' Když zákazník k téže věci přinesl něco nového a karta má v pending_questions replaceable, nahraď ji přes replaces.';

    public function __construct(
        private TopicCards $cards,
        private TurnSubjects $subjects,
        private PendingQuestions $questions,
        private ProposalWording $wording,
        private TurnModes $modes,
        private TurnQuestion $question,
    ) {}

    /**
     * Výsledek pro model s čekající kartou tématu obsahu `$content`, nebo `null`, když otázka smí vzniknout
     * (obsah téma nemá, nebo k němu nic nečeká a na tutéž žádost řemeslník neodpověděl). Karta `$replaces` se nepočítá: tu otázka nahrazuje.
     *
     * @param  array<string, mixed>  $content
     */
    public function refusal(ToolCall $call, ToolRun $run, array $content, ?string $replaces): ?ToolOutcome
    {
        $topic = DecisionTopic::of($content);
        if ($topic === null) {
            return null;
        }
        $replaced = $replaces === null ? null : strtolower($replaces);
        $card = $this->cards->first($run->turn, $run->idempotencyKey, fn (Proposal $card, Proposal $origin, ?string $cardTopic) => $card->id !== $replaced && $cardTopic === $topic);

        if ($card !== null) {
            return $this->deciding($call, $run, $card);
        }
        $secured = $this->cards->securedInTurn($run->turn, $topic);

        if ($secured !== null) {
            return new ToolOutcome(self::ASKED_IN_TURN, cards: new ToolCards(pendingQuestion: $secured));
        }
        // Z kontejneru až tady: předání odpovědí vede přes režimy zpět k nástrojům tahu.
        $answered = $replaces === null ? app(AnsweredRequest::class)->of($run->turn, $content) : null;

        return $answered === null ? null : $this->question->customerBack($call, $run, $answered, self::ALREADY_ANSWERED);
    }

    /** Karta k tématu čeká: model dostane její ID a znění, řemeslník u karty, kterou nahradit nejde, oznámení. */
    private function deciding(ToolCall $call, ToolRun $run, Proposal $card): ToolOutcome
    {
        $wording = CompanyContext::run($run->turn->companyId, fn () => $this->wording->of($card));
        $known = sprintf(self::ALREADY_DECIDING, $card->id, $wording === null ? '' : ': '.$wording);
        $kind = $card->payload['kind'] ?? null;
        if (! $this->modes->of($run->turn->mode)->seesPendingQuestions()) {
            return new ToolOutcome($known, cards: new ToolCards(pendingQuestion: is_string($kind) ? $kind : null));
        }

        $subject = $this->subjects->proposalSubjectOf($run->turn);
        if (CompanyContext::run($run->turn->companyId, fn () => $this->questions->refusesReplacing($run->turn, $subject, $card->id))) {
            return $this->question->waiting($call, $run, $card->id, $known);
        }

        return new ToolOutcome($known.self::REPLACES_HINT, cards: new ToolCards(pendingQuestion: is_string($kind) ? $kind : null));
    }
}

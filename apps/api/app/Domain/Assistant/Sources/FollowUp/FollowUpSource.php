<?php

namespace App\Domain\Assistant\Sources\FollowUp;

use App\Domain\Actions\Action;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\TradesmanQuestionTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RelayedAnswerType;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;

/**
 * Navazující tah (CONTEXT: Navazující tah; #731, #810): vstupem jsou jen slova řemeslníka z návrhu, na který
 * tah navazuje (jeho věta, možnost, kterou ťukl, nebo vlastní slova na kartě), ne odpovědi
 * z jiných karet. Jsou to data, ne pokyn mimo kontrolu tvrzení. U odpovědi na kartu má Bára
 * i svou otázku, „Ano“ samo nic neříká. Vyřízené zprávy má v historii až do konce místnosti, aby
 * věděla, co už zákazník dostal; druhou šablonu předání zákazník nedostane, tu už má.
 */
final readonly class FollowUpSource implements TurnSource
{
    public const string NOT_HERE = 'Tady jen předáváš, co řekl řemeslník, nic nedrž ani nezakládej. Odpověz zákazníkovi, nebo se zeptej řemeslníka.';

    public function __construct(private TurnFollowUps $followUps, private ProposalTypes $types) {}

    public function name(): string
    {
        return TurnFollowUps::TRIGGER;
    }

    public function inputs(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs
    {
        $proposal = $this->proposal($turn);
        $said = $proposal?->answerWords();
        $channel = RoomMessage::query()->whereKey($turn->lastInput())->value('channel');
        $question = $this->question($proposal);

        return $said !== null && is_string($channel)
            ? new TurnInputs([new TurnInput($turn->lastInput(), $channel, $said, $proposal->answered_at ?? CarbonImmutable::now(), $question === null ? null : ['question' => $question, 'asked_at' => null], TurnInput::FROM_TRADESMAN)], RoomCustomer::of($turn->subjectId), historyToEnd: true)
            : new TurnInputs([], null);
    }

    /** Vstupem jsou jen slova řemeslníka z návrhu; co zákazník dopíše za běhu, čeká na běžný tah. */
    public function arrived(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs
    {
        return new TurnInputs([], null);
    }

    public function checkFacts(AssistantTurn $turn): array
    {
        $proposal = $this->proposal($turn);
        $said = $proposal?->answerWords();
        $question = $this->plainQuestion($proposal);

        $message = $proposal?->answerMessage();

        return $said === null ? [] : [['kind' => ClaimCheck::TRADESMAN_WORDS, 'content' => ['said' => $said, ...($message === null ? [] : ['message' => $message]), ...($question === null ? [] : ['question' => $question])]]];
    }

    public function templateOnFallback(): bool
    {
        return false;
    }

    /**
     * Tah jen předává a vyřízené zprávy má v historii: smí číst, odpovědět a zeptat se řemeslníka.
     * Co něco mění (podržení, nová poptávka), odmítne, aby z dřívějšího přání zákazníka nevzniklo nic
     * podruhé. Rozhoduje třída, kterou nástroj deklaruje: akce je zápis, povolená je jen otázka.
     */
    public function refusal(TurnTool $tool): ?string
    {
        return ! is_a($tool->riskType(), Action::class, true) || $tool instanceof TradesmanQuestionTool ? null : self::NOT_HERE;
    }

    public function followsUp(): bool
    {
        return true;
    }

    private function proposal(AssistantTurn $turn): ?Proposal
    {
        $id = $this->followUps->of($turn);

        return $id === null ? null : Proposal::query()->find($id);
    }

    /**
     * Na co se Bára řemeslníka zeptala, jak to říká obsah karty ({@see RelayedAnswerType::relayedQuestion()});
     * předání svou otázku nemá. Navazující tah vzniká jen z karty, která odpověď předává, nebo ze zavřeného
     * předání; obojí je takový druh návrhu.
     */
    private function question(?Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type ?? '');

        return $proposal !== null && $type instanceof RelayedAnswerType ? $type->relayedQuestion($proposal) : null;
    }

    /** Totéž znění pro kontrolu odpovědi, bez pokynu pro Báru ({@see RelayedAnswerType::plainQuestion()}, #1235). */
    private function plainQuestion(?Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type ?? '');

        return $proposal !== null && $type instanceof RelayedAnswerType ? $type->plainQuestion($proposal) : null;
    }
}

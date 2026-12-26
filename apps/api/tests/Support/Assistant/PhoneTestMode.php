<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Models;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Customer\CustomerMode;
use App\Domain\Assistant\Modes\ModeContext;
use App\Domain\Assistant\Modes\PreparesContext;
use App\Domain\Assistant\Modes\SpeaksTimes;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\ToolTimes\SpokenToolTimes;
use App\Domain\Assistant\ToolTimes\ToolTimes;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\InitiatedBy;
use Closure;

/**
 * Režim `phone` jen pro test: hovor modul režimu zatím nemá (TODO(#45) v {@see TurnMode::context()}),
 * nástroje ho ale deklarují. Chová se jako zákaznický režim a zastoupí ho i v jeho kanálech, jen
 * tah běží jako `phone`, takže brána rozhoduje v režimu hovoru.
 */
final readonly class PhoneTestMode implements PreparesContext, SpeaksTimes
{
    public function __construct(private CustomerMode $customer) {}

    /** Registr režimů, ve kterém místo zákaznického režimu stojí tento (po `Turns::registerTestModules()`). */
    public static function register(): void
    {
        app()->forgetInstance(TurnModes::class);
        app()->singleton(TurnModes::class, fn ($app) => new TurnModes([
            ...array_filter(iterator_to_array($app->tagged(AssistantServiceProvider::MODES), false), fn (TurnMode $mode) => ! in_array($mode->name(), [AssistantMode::Tradesman->value, AssistantMode::Customer->value], true)),
            $app->make(TradesmanTestMode::class),
            $app->make(self::class),
        ], $app->make(Channels::class), $app->make(Models::class)));
        // Subjekty tahu drží registr režimů (místnost se ptá na čekající otázky).
        app()->forgetInstance(TurnSubjects::class);
        app()->forgetInstance(TurnTools::class);
    }

    public function name(): string
    {
        return AssistantMode::Phone->value;
    }

    public function mode(): AssistantMode
    {
        return AssistantMode::Phone;
    }

    public function toolTimes(): ToolTimes
    {
        return new SpokenToolTimes;
    }

    public function actor(AssistantTurn $turn): Actor
    {
        return $this->customer->actor($turn);
    }

    public function scope(AssistantTurn $turn): TurnScope
    {
        return $this->customer->scope($turn);
    }

    public function memoryAudience(AssistantTurn $turn): MemoryAudience
    {
        return $this->customer->memoryAudience($turn);
    }

    public function toolCallAdvice(): ?int
    {
        return $this->customer->toolCallAdvice();
    }

    public function toolCallNotice(): string
    {
        return $this->customer->toolCallNotice();
    }

    public function toolCallReminder(int $calls): string
    {
        return $this->customer->toolCallReminder($calls);
    }

    public function atRoundGuard(AssistantTurn $turn): TurnFinish
    {
        return $this->customer->atRoundGuard($turn);
    }

    public function answerTool(): ?string
    {
        return $this->customer->answerTool();
    }

    public function instructions(): string
    {
        return $this->customer->instructions();
    }

    public function thinking(): Thinking
    {
        return $this->customer->thinking();
    }

    public function effort(): ?Effort
    {
        return $this->customer->effort();
    }

    public function parallelToolCalls(): bool
    {
        return $this->customer->parallelToolCalls();
    }

    public function takesInputsMidTurn(): bool
    {
        return false;
    }

    public function seesPendingQuestions(): bool
    {
        return $this->customer->seesPendingQuestions();
    }

    public function prepareContext(AssistantTurn $turn, TurnInputs $inputs): Closure
    {
        return $this->customer->prepareContext($turn, $inputs);
    }

    public function context(AssistantTurn $turn, TurnInputs $inputs): ModeContext
    {
        return $this->customer->context($turn, $inputs);
    }

    public function sources(): array
    {
        return $this->customer->sources();
    }

    public function startsFrom(): string
    {
        return TurnJournal::MESSAGE;
    }

    public function queue(): string
    {
        return 'assistant';
    }

    public function proposalOrigin(): InitiatedBy
    {
        return $this->customer->proposalOrigin();
    }

    public function cardOutcomeGoesToDecider(): bool
    {
        return $this->customer->cardOutcomeGoesToDecider();
    }

    public function stream(AssistantTurn $turn): ?Closure
    {
        return $this->customer->stream($turn);
    }

    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        return $this->customer->handOver($turn, $callKey, $outcome);
    }

    public function finish(TurnEnd $end): TurnFinish
    {
        return $this->customer->finish($end);
    }

    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool
    {
        return $this->customer->notifiesCustomer($turn, $inputs);
    }

    public function answered(AssistantTurn $turn): bool
    {
        return $this->customer->answered($turn);
    }

    public function fallBack(AssistantTurn $turn, TurnInputs $inputs, TurnFallback $fallback): void
    {
        $this->customer->fallBack($turn, $inputs, $fallback);
    }

    public function afterFallback(AssistantTurn $turn): void {}
}

<?php

namespace App\Domain\Proposals\Types\Question;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\AnswerCuesThinkingType;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\AnswerWakesThinking;
use App\Domain\Proposals\Types\CarriesCustomerWords;
use App\Domain\Proposals\Types\ClosableInConversationType;
use App\Domain\Proposals\Types\ConfirmsOfferedTime;
use App\Domain\Proposals\Types\CustomerLeftWaitingType;
use App\Domain\Proposals\Types\DecisionCardType;
use App\Domain\Proposals\Types\ExplainsChoice;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\RaisedOutsideTurnType;
use App\Domain\Proposals\Types\RelayedAnswerType;
use App\Domain\Proposals\Types\RoomReturn;
use App\Domain\Proposals\Types\Settlement;
use App\Domain\Proposals\Types\SpokenAnswerType;
use App\Domain\Proposals\Types\SupersedableType;
use App\Domain\Proposals\Types\WarnsTradesman;

/**
 * Otázka: potřebuje odpověď. Obsah je modul v registru {@see QuestionContents} podle
 * diskriminátoru `kind` (věta parťáka `text`, předání z tahu `handoff`); druh se podle obsahu
 * nevětví. Řemeslník vybere jednu z možností, které obsah nabízí (`{"option": …}`), nebo
 * odpoví vlastními slovy (`{"text": …}`, kromě obsahu {@see OptionsOnly}); odpověď dostane parťák v dalším tahu a kód jí
 * nerozumí. Obsah smí k vybrané možnosti určit odložený příkaz, který exekutor provede
 * (`QuestionContent::command`). Bez odpovědi se jednou připomene. Odpověď na otázku, kterou položil Hlídač, ho probudí
 * ({@see AnswerCuesThinkingType}, #1178); odpověď na jinou jen tehdy, když to řekne její obsah ({@see AnswerWakesThinking}, #1522).
 */
final readonly class QuestionType implements AnswerCuesThinkingType, AnswerWakesThinking, CarriesCustomerWords, ClosableInConversationType, ConfirmsOfferedTime, CustomerLeftWaitingType, DecisionCardType, ExplainsChoice, PayloadForModel, RaisedOutsideTurnType, RelayedAnswerType, SpokenAnswerType, SupersedableType, WarnsTradesman
{
    public const string NAME = 'question';

    public function __construct(private QuestionContents $contents) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $payload, SubjectRef $subject): void
    {
        $this->contents->of($payload, 'invalid_payload')->validate($payload, 'invalid_payload');
    }

    /**
     * `oneOf` obsahů z registru v jeho pořadí. Obsahy se stejným tvarem kromě `kind` jsou jedna
     * varianta s výčtem `kind`, ať kontrakt každý tvar nese jednou.
     */
    public function payloadSchema(string $object): string
    {
        $shapes = [];
        $kinds = [];
        foreach ($this->contents->all() as $content) {
            /** @var array{properties: array<string, mixed>} $schema */
            $schema = json_decode($content->payloadSchema(), true, flags: JSON_THROW_ON_ERROR);
            $shape = $schema;
            unset($shape['properties']['kind']);
            $key = PayloadSchema::json($shape);
            $shapes[$key] ??= $schema;
            $kinds[$key][] = $content->name();
        }
        $variants = [];
        foreach ($shapes as $key => $schema) {
            $schema['properties']['kind'] = PayloadSchema::names(...$kinds[$key]);
            $variants[] = $schema;
        }

        return PayloadSchema::json(['oneOf' => $variants]);
    }

    public function canSupersede(array $payload): bool
    {
        return $this->contents->tryOf($payload)?->supersedable($payload) === true;
    }

    public function closesInConversation(array $payload): bool
    {
        return $this->contents->closesInConversation($payload);
    }

    /**
     * Říká obsah otázky značkou {@see AnsweredBySentence}, nebo podle obsahu karty ({@see AnsweredBySentenceWhen}); obsah, který registr nezná, větou nevyřídí (fail-closed). Možnosti,
     * které obsah značkou {@see CardOnlyAnswers} vyhradí ťuknutí na kartě, mezi odpověďmi větou nejsou.
     *
     * @throws Rejection
     */
    public function sentenceAnswers(Proposal $proposal): ?AnswerOptions
    {
        $content = $this->contents->tryOf($proposal->payload);
        if (! $content instanceof AnsweredBySentence && ! ($content instanceof AnsweredBySentenceWhen && $content->answeredBySentence($proposal->payload))) {
            return null;
        }
        $cardOnly = $content instanceof CardOnlyAnswers ? $content->cardOnlyOptions($proposal->payload) : [];
        $all = $this->answerOptions($proposal);

        return new AnswerOptions(array_values(array_filter($all->choices, fn (array $choice): bool => ! in_array($choice['option'] ?? null, $cardOnly, true))), $all->freeTextField, $all->morningAt);
    }

    /** Říká obsah otázky ({@see QuestionContent::raisedOutsideTurn()}); karta, kterou založil tah, mimo tah nevznikla. */
    public function raisedOutsideTurn(Proposal $proposal): bool
    {
        return $proposal->turn_id === null && $this->contents->tryOf($proposal->payload)?->raisedOutsideTurn() === true;
    }

    public function signable(): bool
    {
        return false;
    }

    public function requiresSignature(array $payload): bool
    {
        return false;
    }

    public function followUp(): string
    {
        return 'remind_once';
    }

    public function answer(Proposal $proposal, array $answer): Answer
    {
        if (array_key_exists('option', $answer)) {
            PayloadFields::only($answer, ['option'], [], 'invalid_answer');

            return new Answer(['option' => PayloadFields::oneOf($answer, 'option', $this->options($proposal, 'invalid_answer'), 'invalid_answer')]);
        }

        if ($this->contents->tryOf($proposal->payload) instanceof OptionsOnly) {
            throw new Rejection('invalid_answer', 'Na tuhle otázku se odpovídá jen vybranou možností.');
        }
        PayloadFields::only($answer, ['text'], [], 'invalid_answer');

        return new Answer(['text' => PayloadFields::message($answer, 'text', 'invalid_answer')]);
    }

    /** Možnosti z obsahu (`{"option": …}`) a odpověď vlastními slovy (`{"text": …}`), pokud ji obsah nevylučuje ({@see OptionsOnly}). */
    public function answerOptions(Proposal $proposal): AnswerOptions
    {
        return new AnswerOptions(array_map(fn (string $option) => ['option' => $option], $this->options($proposal, 'invalid_payload')), $this->contents->tryOf($proposal->payload) instanceof OptionsOnly ? null : 'text');
    }

    /** @throws Rejection */
    public function appointmentIds(Proposal $proposal): array
    {
        return $this->contents->of($proposal->payload, 'invalid_payload')->appointmentIds($proposal->payload);
    }

    /** @throws Rejection */
    public function customerInputId(Proposal $proposal): ?string
    {
        return $this->contents->of($proposal->payload, 'invalid_payload')->customerInputId($proposal->payload);
    }

    /**
     * Možnosti, které obsah otázky nabízí; neznámý obsah je odmítnutí `$code`.
     *
     * @return list<string>
     *
     * @throws Rejection
     */
    private function options(Proposal $proposal, string $code): array
    {
        return $this->contents->of($proposal->payload, $code)->options($proposal->payload);
    }

    /** Znění říká obsah otázky; obsah, který registr nezná, znění nemá. */
    public function spokenQuestion(Proposal $proposal): ?string
    {
        return $this->contents->tryOf($proposal->payload)?->spokenQuestion($proposal->payload);
    }

    /** Co odpověď řekla, slovy obsahu otázky ({@see QuestionContent::spokenAnswer()}); obsah bez znění zprávou není. */
    public function spokenAnswer(Proposal $proposal): ?string
    {
        $content = $this->contents->tryOf($proposal->payload);

        if ($content === null || $content->spokenQuestion($proposal->payload) === null) {
            return null;
        }

        return $content->spokenAnswer($proposal->payload, $proposal->answer ?? []);
    }

    public function colleagueNotice(Proposal $proposal, string $colleague): ?string
    {
        return match ($proposal->outcome) {
            SettlementOutcome::Answered => "To má {$colleague} zodpovězené.",
            SettlementOutcome::Failed => "To má {$colleague} zodpovězené, ale nepovedlo se to.",
            SettlementOutcome::Withdrawn => "To má {$colleague} zrušené.",
            SettlementOutcome::Approved, SettlementOutcome::Declined, null => null,
        };
    }

    /** Říká obsah otázky; obsah, který registr nezná, nic nepředává (fail-closed). */
    public function relaysAnswer(Proposal $proposal): bool
    {
        return $this->contents->tryOf($proposal->payload)?->relaysAnswer($proposal->answer ?? []) === true;
    }

    /** Říká obsah otázky podle odpovědi, jen když se odpověď provedla; obsah, který registr nezná, šablonu nepošle. */
    public function leavesCustomerWaiting(Proposal $proposal): bool
    {
        return $proposal->outcome === SettlementOutcome::Answered
            && $this->contents->tryOf($proposal->payload)?->leavesCustomerWaiting($proposal->answer ?? []) === true;
    }

    /** Znění pro člověka říká obsah otázky; obsah, který registr nezná, znění nemá (#1235). */
    public function plainQuestion(Proposal $proposal): ?string
    {
        return $this->contents->tryOf($proposal->payload)?->plainQuestion($proposal->payload);
    }

    /** Znění říká obsah otázky; obsah, který registr nezná, znění nemá. */
    public function relayedQuestion(Proposal $proposal): ?string
    {
        return $this->contents->tryOf($proposal->payload)?->relayedQuestion($proposal->payload);
    }

    /** Téma říká obsah otázky; obsah, který registr nezná, téma nemá. */
    public function relayedTopic(Proposal $proposal): ?string
    {
        return $this->contents->tryOf($proposal->payload)?->decisionTopic($proposal->payload);
    }

    /** Potvrzený čas říká obsah otázky, který tu schopnost má; ostatní obsahy a obsah, který registr nezná, žádný (fail-closed). */
    public function confirmedTime(array $payload, array $answer): ?array
    {
        $content = $this->contents->tryOf($payload);

        return $content instanceof ConfirmsOfferedTime ? $content->confirmedTime($payload, $answer) : null;
    }

    /** Upozornění pro řemeslníka říká obsah otázky, který tu schopnost má; ostatní obsahy a obsah, který registr nezná, žádné. */
    public function warnedQuestion(array $payload): ?string
    {
        $content = $this->contents->tryOf($payload);

        return $content instanceof WarnsTradesman ? $content->warnedQuestion($payload) : null;
    }

    /** Slova zákazníka říká obsah otázky, který tu schopnost má; ostatní obsahy a obsah, který registr nezná, žádná. */
    public function customerWords(array $payload): ?string
    {
        $content = $this->contents->tryOf($payload);

        return $content instanceof CarriesCustomerWords ? $content->customerWords($payload) : null;
    }

    /** Říká obsah otázky, který tu schopnost má; ostatní obsahy a obsah, který registr nezná, odpovědí myšlení nebudí. */
    public function answerWakesThinking(array $payload, array $answer): bool
    {
        $content = $this->contents->tryOf($payload);

        return $content instanceof AnswerWakesThinking && $content->answerWakesThinking($payload, $answer);
    }

    /** Říká obsah otázky, který tu schopnost má; ostatní obsahy a obsah, který registr nezná, volbu nevykládají. */
    public function choiceMeaning(array $payload, array $answer, ?array $done): ?string
    {
        $content = $this->contents->tryOf($payload);

        return $content instanceof ExplainsChoice ? $content->choiceMeaning($payload, $answer, $done) : null;
    }

    /** Říká obsah otázky, který tu schopnost má; ostatní obsahy a obsah, který registr nezná, jdou, jak jsou uložené. */
    public function payloadForModel(array $payload): array
    {
        $content = $this->contents->tryOf($payload);

        return $content instanceof PayloadForModel ? $content->payloadForModel($payload) : $payload;
    }

    /** Co se stane, říká obsah; neznámý obsah se zavře jako každá jiná otázka. */
    public function onRoomReturn(Proposal $proposal): RoomReturn
    {
        return $this->contents->tryOf($proposal->payload)?->onRoomReturn($proposal->payload) ?? RoomReturn::close();
    }

    /** @throws Rejection */
    public function settle(Proposal $proposal): Settlement
    {
        $content = $this->contents->of($proposal->payload, 'invalid_payload');

        return new Settlement(SettlementOutcome::Answered, $content->command($proposal->payload, $proposal->answer ?? []));
    }
}

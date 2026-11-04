<?php

namespace App\Domain\Proposals\Types\Question;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\Settlement;

/**
 * Otázka: potřebuje odpověď. Obsah je modul v registru {@see QuestionContents} podle
 * diskriminátoru `kind` (věta parťáka `text`, předání z tahu `handoff`); druh se podle obsahu
 * nevětví. Řemeslník vybere jednu z možností, které obsah nabízí (`{"option": …}`), nebo
 * odpoví vlastními slovy (`{"text": …}`); odpověď dostane parťák v dalším tahu a kód jí
 * nerozumí. Obsah smí k vybrané možnosti určit odložený příkaz, který exekutor provede
 * (`QuestionContent::command`). Bez odpovědi se jednou připomene.
 */
final readonly class QuestionType implements ProposalType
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
            $options = $this->contents->of($proposal->payload, 'invalid_answer')->options($proposal->payload);

            return new Answer(['option' => PayloadFields::oneOf($answer, 'option', $options, 'invalid_answer')]);
        }

        PayloadFields::only($answer, ['text'], [], 'invalid_answer');

        return new Answer(['text' => PayloadFields::text($answer, 'text', 'invalid_answer')]);
    }

    /** Možnosti z obsahu (`{"option": …}`) a vždy i odpověď vlastními slovy (`{"text": …}`). */
    public function answerOptions(Proposal $proposal): AnswerOptions
    {
        $options = $this->contents->of($proposal->payload, 'invalid_payload')->options($proposal->payload);

        return new AnswerOptions(array_map(fn (string $option) => ['option' => $option], $options), 'text');
    }

    /** @throws Rejection */
    public function settle(Proposal $proposal): Settlement
    {
        $content = $this->contents->of($proposal->payload, 'invalid_payload');

        return new Settlement(SettlementOutcome::Answered, $content->command($proposal->payload, $proposal->answer ?? []));
    }
}

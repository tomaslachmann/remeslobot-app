<?php

namespace App\Domain\Proposals\Types\Question;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\PayloadFields;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\Settlement;

/**
 * Otázka: potřebuje odpověď. Obsah je buď věta parťáka (`{"text": …, "options"?: […]}`),
 * nebo předání z tahu (`{"handoff": {…}}`, {@see HandoffRefs}): odkazy a kód, ze kterých
 * otázku složí aplikace. Řemeslník vybere jednu z nabídnutých možností (`{"option": …}`),
 * nebo odpoví vlastními slovy (`{"text": …}`); odpověď dostane parťák v dalším tahu a kód jí
 * nerozumí. Bez odpovědi se jednou připomene.
 */
final readonly class QuestionType implements ProposalType
{
    public const string NAME = 'question';

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $payload, SubjectRef $subject): void
    {
        if (array_key_exists('handoff', $payload)) {
            PayloadFields::only($payload, ['handoff'], [], 'invalid_payload');
            HandoffRefs::validate(PayloadFields::object($payload, 'handoff', 'invalid_payload'), 'invalid_payload');

            return;
        }
        PayloadFields::only($payload, ['text'], ['options'], 'invalid_payload');
        PayloadFields::text($payload, 'text', 'invalid_payload');

        if (array_key_exists('options', $payload)) {
            PayloadFields::texts($payload, 'options', 'invalid_payload');
        }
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
            /** @var list<string> $options */
            $options = $proposal->payload['options'] ?? [];

            return new Answer(['option' => PayloadFields::oneOf($answer, 'option', $options, 'invalid_answer')]);
        }

        PayloadFields::only($answer, ['text'], [], 'invalid_answer');

        return new Answer(['text' => PayloadFields::text($answer, 'text', 'invalid_answer')]);
    }

    public function settle(Proposal $proposal): Settlement
    {
        return new Settlement(SettlementOutcome::Answered);
    }
}

<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\RoomReturn;
use App\Domain\Proposals\Types\Settlement;

/**
 * Druh návrhu registrovaný jen v testu („hlasování“): ukazuje, že nový druh je jen modul
 * a registrace, bez změny jádra. Odpověď je číslo 1–5, bez odpovědi ho postrčí `nudge`.
 */
final class PollType implements ProposalType
{
    public function name(): string
    {
        return 'poll';
    }

    public function validate(array $payload, SubjectRef $subject): void
    {
        if (array_keys($payload) !== ['scale']) {
            throw new Rejection('invalid_payload', 'Hlasování má jen stupnici.');
        }
    }

    public function payloadSchema(string $object): string
    {
        return PayloadSchema::json(PayloadSchema::object(['scale' => ['type' => ['integer', 'string']]]));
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
        return 'nudge';
    }

    public function answer(Proposal $proposal, array $answer): Answer
    {
        $score = $answer['score'] ?? null;

        return is_int($score) && $score >= 1 && $score <= 5
            ? new Answer(['score' => $score])
            : throw new Rejection('invalid_answer', 'Hlas je číslo 1–5.');
    }

    public function answerOptions(Proposal $proposal): AnswerOptions
    {
        return new AnswerOptions(array_map(fn (int $score) => ['score' => $score], range(1, 5)));
    }

    public function appointmentIds(Proposal $proposal): array
    {
        return [];
    }

    public function customerInputId(Proposal $proposal): null
    {
        return null;
    }

    public function settle(Proposal $proposal): Settlement
    {
        return new Settlement(SettlementOutcome::Answered);
    }

    public function onRoomReturn(Proposal $proposal): RoomReturn
    {
        return RoomReturn::close();
    }
}

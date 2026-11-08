<?php

namespace App\Domain\Proposals\Types\Notice;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\RoomReturn;
use App\Domain\Proposals\Types\Settlement;

/**
 * Oznámení: jen informace pro řemeslníka (`{"text": …}`). Odpovědí je „beru na vědomí“
 * (`{"acknowledged": true}`); bez ní se nic nepřipomíná a nic se neprovede.
 */
final readonly class NoticeType implements ProposalType
{
    public const string NAME = 'notice';

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $payload, SubjectRef $subject): void
    {
        PayloadSchema::only($payload, self::shape(), 'invalid_payload');
        PayloadFields::text($payload, 'text', 'invalid_payload');
    }

    public function payloadSchema(string $object): string
    {
        return PayloadSchema::json(self::shape());
    }

    /**
     * Tvar obsahu: schéma pro kontrakt i seznam polí pro validaci.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function shape(): array
    {
        return PayloadSchema::object(['text' => PayloadSchema::TEXT]);
    }

    public function signable(): bool
    {
        return false;
    }

    public function requiresSignature(array $payload): bool
    {
        return false;
    }

    public function followUp(): ?string
    {
        return null;
    }

    public function answer(Proposal $proposal, array $answer): Answer
    {
        PayloadFields::only($answer, ['acknowledged'], [], 'invalid_answer');
        if ($answer['acknowledged'] !== true) {
            throw new Rejection('invalid_answer', 'Oznámení jde jen vzít na vědomí.');
        }

        return new Answer(['acknowledged' => true]);
    }

    public function answerOptions(Proposal $proposal): AnswerOptions
    {
        return new AnswerOptions([['acknowledged' => true]]);
    }

    public function appointmentIds(Proposal $proposal): array
    {
        return $proposal->subject_type === AppointmentSubject::NAME ? [$proposal->subject_id] : [];
    }

    public function customerInputId(Proposal $proposal): null
    {
        return null;
    }

    public function settle(Proposal $proposal): Settlement
    {
        return new Settlement(SettlementOutcome::Answered);
    }

    /** Oznámení říká, co se stalo, a to platí dál. */
    public function onRoomReturn(Proposal $proposal): RoomReturn
    {
        return RoomReturn::keep();
    }
}

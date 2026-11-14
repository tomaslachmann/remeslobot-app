<?php

namespace App\Domain\Proposals\Commands\SendOverInitiatedLimit;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\Actions\RequeueOverInitiatedLimit;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;

final readonly class SendOverInitiatedLimitCommand implements DeferredCommand
{
    public const string NAME = 'send_over_initiated_limit';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['message_id', 'attempt'], [], 'invalid_payload');
        PayloadFields::id($input, 'message_id', 'invalid_payload');
        PayloadFields::count($input, 'attempt', 'invalid_payload');

        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Souhlas s odesláním patří do místnosti zprávy.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::assistant($command->companyId);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{message_id: string, attempt: int} $input */
        $input = $command->input;

        // Nový pokus odejde po konci okna na vrácení jako první zařazení, ne až s další minutou plánovače.
        return DispatchMessage::afterQueued($command->companyId, $this->actions->run($actor, new RequeueOverInitiatedLimit($input['message_id'], $input['attempt'], $command->proposalId), $command->idempotencyKey));
    }
}

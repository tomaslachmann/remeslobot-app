<?php

namespace App\Domain\Proposals\Commands\ResendMessage;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\PayloadFields;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;

/**
 * „Nevím, jestli … došla. Poslat znovu?“ (#36, rozhodnutí zakladatele 3. 11. 2026, bod 5):
 * zprávu ve stavu `unknown`, kterou ani dohledání u poskytovatele nevyjasnilo, po souhlasu
 * řemeslníka zařadí znovu jako nový pokus. Sama nikdy znovu nepošle; zamítnutí ji nechá
 * `unknown`. Vstup `{message_id}`: odchozí zpráva místnosti návrhu.
 *
 * Jen zápis v transakci exekutora (kontrakt {@see DeferredCommand::execute()}): zprávu odešle
 * dispečer odchozích zpráv po commitu.
 */
final readonly class ResendMessageCommand implements DeferredCommand
{
    public const string NAME = 'resend_message';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['message_id'], [], 'invalid_payload');
        $messageId = PayloadFields::id($input, 'message_id', 'invalid_payload');

        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Opakované odeslání patří do místnosti.');
        }
        $message = RoomMessage::query()->whereKey($messageId)->where('room_id', $subject->id)->where('direction', MessageDirection::Outbound)->first();

        if ($message?->status !== OutboundStatus::Unknown) {
            throw new Rejection('invalid_payload', 'Znovu jde poslat jen odchozí zprávu místnosti, o které se neví, jestli došla.');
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
        /** @var array{message_id: string} $input */
        $input = $command->input;

        return $this->actions->run($actor, new RequeueMessage($input['message_id']), $command->idempotencyKey);
    }
}

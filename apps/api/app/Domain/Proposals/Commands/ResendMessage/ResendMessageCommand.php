<?php

namespace App\Domain\Proposals\Commands\ResendMessage;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;

/**
 * „Nevím, jestli … došla. Poslat znovu?“ (#36, rozhodnutí zakladatele 3. 11. 2026, bod 5):
 * zprávu ve stavu `unknown`, kterou ani dohledání u poskytovatele nevyjasnilo, po souhlasu
 * řemeslníka zařadí znovu jako nový pokus. Sama nikdy znovu nepošle; zamítnutí ji nechá
 * `unknown`. Stejně „Poslat i tak?“ u zprávy, kterou dispečer stáhl a nechal rozhodnutí na
 * řemeslníkovi (`reason`: e-mail starší 24 h `expired`, zákazník mezitím napsal; viz
 * {@see RequeueMessage}).
 *
 * Vstup jsou jen odkazy `{message_id, person_id, reason?}` (rozhodnutí zakladatele 3. 11. 2026:
 * „Odkazy, větu složí aplikace“); jméno zákazníka se do návrhu nekopíruje.
 *
 * Jen zápis v transakci exekutora (kontrakt {@see DeferredCommand::execute()}): zprávu odešle
 * dispečer odchozích zpráv po commitu.
 */
final readonly class ResendMessageCommand implements DeferredCommand
{
    public const string NAME = 'resend_message';

    public function __construct(private Actions $actions, private CustomerOutbox $outbox) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['message_id', 'person_id'], ['reason'], 'invalid_payload');
        $messageId = PayloadFields::id($input, 'message_id', 'invalid_payload');
        PayloadFields::id($input, 'person_id', 'invalid_payload', nullable: true);
        $reason = array_key_exists('reason', $input) ? PayloadFields::text($input, 'reason', 'invalid_payload') : null;

        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Opakované odeslání patří do místnosti.');
        }
        if ($messageId === null || ! $this->outbox->resendable($subject->id, $messageId, $reason)) {
            throw new Rejection('invalid_payload', 'Znovu jde poslat jen odchozí zprávu místnosti, o které se neví, jestli došla, nebo kterou dispečer z uvedeného důvodu stáhl.');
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

        // Nový pokus odejde po konci okna na vrácení jako první zařazení, ne až s další minutou plánovače.
        return DispatchMessage::afterQueued($command->companyId, $this->actions->run($actor, new RequeueMessage($input['message_id'], $command->proposalId), $command->idempotencyKey));
    }
}

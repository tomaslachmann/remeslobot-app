<?php

namespace App\Domain\Proposals\Commands\CustomerReply;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\PayloadFields;
use App\Domain\Rooms\InitiatedBy;
use Illuminate\Contracts\Container\Container;

/**
 * Odpověď zákazníkovi ke schválení (návrh §1.4, §2.4): po souhlasu ji exekutor předá odchozí
 * zprávě do místnosti, které návrh patří, s původem `initiated_by` určeným při vzniku návrhu
 * (Hlídač `assistant`, rozhovor se zákazníkem `reply`, diktát řemeslníka `tradesman`). Původ
 * je v obsahu návrhu, takže ho kryje otisk i podpis a po vzniku se změnit nedá. Odesílá
 * parťák (`Actor::assistant`), schvalující řemeslník je v datech zprávy.
 */
final readonly class CustomerReplyCommand implements DeferredCommand
{
    public function __construct(private Container $container) {}

    public function name(): string
    {
        return 'customer_reply';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['initiated_by', 'reply'], [], 'invalid_payload');
        PayloadFields::oneOf($input, 'initiated_by', array_column(InitiatedBy::cases(), 'value'), 'invalid_payload');
        PayloadFields::object($input, 'reply', 'invalid_payload');

        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Odpověď zákazníkovi patří do místnosti.');
        }
        if (! $this->container->bound(CustomerReplies::class)) {
            throw new Rejection('command_unavailable', 'Odchozí zprávy zatím nejsou (#36), odpověď zákazníkovi nejde navrhnout.');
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
        /** @var array{initiated_by: string, reply: array<string, mixed>} $input */
        $input = $command->input;

        return $this->container->make(CustomerReplies::class)->send(
            $actor,
            new CustomerReply($command->proposalId, $command->subject->id, $input['reply'], InitiatedBy::from($input['initiated_by']), $command->approvedBy),
            $command->idempotencyKey,
        );
    }
}

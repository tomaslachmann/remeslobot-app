<?php

namespace App\Domain\Proposals\Commands\CustomerReply;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Types\PayloadFields;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Room;
use Illuminate\Contracts\Container\Container;

/**
 * Odpověď zákazníkovi ke schválení (návrh §1.4, §2.4): po souhlasu ji exekutor předá odchozí
 * zprávě s původem `initiated_by` určeným při vzniku návrhu (Hlídač `assistant`, rozhovor se
 * zákazníkem `reply`, diktát řemeslníka `tradesman`). Původ je v obsahu návrhu, takže ho kryje
 * otisk i podpis a po vzniku se změnit nedá.
 */
final readonly class CustomerReplyCommand implements DeferredCommand
{
    public function __construct(private Container $container) {}

    public function name(): string
    {
        return 'customer_reply';
    }

    public function validate(array $input): void
    {
        PayloadFields::only($input, ['room_id', 'initiated_by', 'reply'], [], 'invalid_payload');
        PayloadFields::oneOf($input, 'initiated_by', array_column(InitiatedBy::cases(), 'value'), 'invalid_payload');
        PayloadFields::object($input, 'reply', 'invalid_payload');
        AggregateLookup::find(Room::class, PayloadFields::text($input, 'room_id', 'invalid_payload'));

        if (! $this->container->bound(CustomerReplies::class)) {
            throw new Rejection('command_unavailable', 'Odchozí zprávy zatím nejsou (#36), odpověď zákazníkovi nejde navrhnout.');
        }
    }

    public function execute(ApprovedCommand $command): Result
    {
        /** @var array{room_id: string, initiated_by: string, reply: array<string, mixed>} $input */
        $input = $command->input;

        return $this->container->make(CustomerReplies::class)->send(
            $command->actor,
            new CustomerReply($command->proposalId, $input['room_id'], $input['reply'], InitiatedBy::from($input['initiated_by'])),
            $command->idempotencyKey,
        );
    }
}

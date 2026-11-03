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
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;

/**
 * Odpověď zákazníkovi ke schválení (návrh §1.4, §2.4): po souhlasu ji exekutor předá odchozí
 * zprávě do místnosti, které návrh patří, s původem `initiated_by` určeným při vzniku návrhu
 * (Hlídač `assistant`, rozhovor se zákazníkem `reply`, diktát řemeslníka `tradesman`). Původ
 * je v obsahu návrhu, takže ho kryje otisk i podpis a po vzniku se změnit nedá. Odesílá
 * parťák (`Actor::assistant`), schvalující řemeslník je v datech zprávy.
 *
 * Zprávu předá stejnou hranicí jako tah ({@see CustomerOutbox}): kanál, persona a oznámení AI
 * platí i pro schválenou odpověď. Vstup místnosti, na který odpověď odpovídá
 * (`reply_to_input_id`, z tahu, který návrh založil), určí kanál; `null` (Hlídač, diktát bez
 * vstupu zákazníka) = kanál poslední příchozí zprávy. Zmizí-li vstup do provedení (výmaz člověka,
 * #73), hranice vrátí odmítnutí `input_gone` (bez příchozí zprávy `no_reply_channel`) a návrh
 * skončí `failed`. Odchozí zprávy (#36) nesmí port napojit dřív než #128
 * (kontrakt {@see DeferredCommand::execute()}: jen zápis v transakci, odeslání po commitu).
 * Dokud nejsou, návrh odpovědi zákazníkovi nevznikne (`command_unavailable`).
 */
final readonly class CustomerReplyCommand implements DeferredCommand
{
    public function __construct(private CustomerOutbox $outbox) {}

    public function name(): string
    {
        return 'customer_reply';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['initiated_by', 'reply', 'reply_to_input_id'], [], 'invalid_payload');
        PayloadFields::id($input, 'reply_to_input_id', 'invalid_payload', nullable: true);
        PayloadFields::oneOf($input, 'initiated_by', array_column(InitiatedBy::cases(), 'value'), 'invalid_payload');
        PayloadFields::object($input, 'reply', 'invalid_payload');

        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Odpověď zákazníkovi patří do místnosti.');
        }
        $replyTo = $input['reply_to_input_id'];

        if (is_string($replyTo) && ! $this->outbox->canReplyTo($subject->id, $replyTo)) {
            throw new Rejection('invalid_payload', 'Vstup, na který odpověď odpovídá, není příchozí zpráva místnosti.');
        }
        if (! $this->outbox->available()) {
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
        /** @var array{initiated_by: string, reply: array<string, mixed>, reply_to_input_id: string|null} $input */
        $input = $command->input;

        return $this->outbox->send(
            $actor,
            $command->subject->id,
            new ApprovedReply($command->proposalId, $input['reply'], $command->approvedBy),
            InitiatedBy::from($input['initiated_by']),
            $command->idempotencyKey,
            $input['reply_to_input_id'],
        );
    }
}

<?php

namespace App\Domain\Proposals\Commands\PhoneContact;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Contacts\Actions\ForgetHeldMessages;
use App\Domain\Contacts\Contacts;
use App\Domain\People\Actions\ResolveSender;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Screening\PrivateContact\DeliverHeldMessages;

/**
 * Odpověď na kartu „Je to zákazník?“ (#238, `phone_contact`), `{phone, customer}`. Zákazník: založí ho stejně jako příchozí
 * zpráva z neznámého čísla ({@see ResolveSender}) a zadržené zprávy doručí job, protože příjem zprávy do transakce
 * exekutora nepatří ({@see DeliverHeldMessages}). Soukromé: zprávy smaže a číslo označí ({@see ForgetHeldMessages}).
 *
 * Zámek kontaktů bere jako první: zpráva, která přijde během odpovědi, je buď zadržená dřív (a doručí ji job), nebo už
 * najde člověka.
 */
final readonly class PhoneContactCommand implements DeferredCommand
{
    public const string NAME = 'resolve_phone_contact';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** @throws Rejection neplatný vstup, karta mimo rozhovor řemeslníka */
    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['phone', 'customer'], [], 'invalid_payload');
        PayloadFields::text($input, 'phone', 'invalid_payload');
        PayloadFields::flag($input, 'customer', 'invalid_payload');
        if ($subject->type !== ConversationSubject::NAME) {
            throw new Rejection('invalid_subject', 'Otázka na číslo z kontaktů patří do rozhovoru řemeslníka.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{phone: string, customer: bool} $input */
        $input = $command->input;
        Contacts::lock();
        if (! $input['customer']) {
            return $this->actions->run($actor, new ForgetHeldMessages($input['phone'], private: true), $command->idempotencyKey);
        }

        $result = $this->actions->run($actor, new ResolveSender('phone', $input['phone']), $command->idempotencyKey);
        $personId = $result->data['person_id'] ?? null;
        if ($result->ok() && is_string($personId)) {
            dispatch(new DeliverHeldMessages($command->companyId, $personId))->afterCommit();
        }

        return $result;
    }
}

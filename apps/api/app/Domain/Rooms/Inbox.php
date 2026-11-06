<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\People\PersonLookup;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\Internal\InboundChecks;
use App\Domain\Rooms\Internal\InboundIdentity;
use App\Domain\Rooms\Senders\Sender;
use App\Domain\Rooms\Senders\SenderIdentification;
use App\Domain\Rooms\Senders\SenderKind;
use App\Support\Database\Jsonb;
use App\Support\Database\NulInJsonb;
use App\Support\Database\OutsideTransaction;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Jediný vstup příchozích zpráv do místností (šev 1). Adaptér kanálu (výloha #23, SMS #37,
 * mail #38, telefon #45, sdílení #85) zná firmu, které zpráva přišla, a předá zprávu, jak
 * ji dostal.
 *
 * Nejdřív jen čte a kontroluje: kanál, ID poskytovatele, lidé z adaptéru, odesílatel
 * ({@see SenderIdentification}) a opakované doručení. Odmítnutí, vyřazený odesílatel ani
 * duplicita tak nic nezapíšou (ani osobní údaje do záznamu příkazů). Pak dva samostatné
 * příkazy (agregát = jedna transakce, ADR 0038): `ResolveSender` u nového odesílatele
 * a {@see ReceiveMessage}, který kontroly pod zámkem zopakuje proti souběhu.
 */
final readonly class Inbox
{
    public function __construct(
        private Actions $actions,
        private SenderIdentification $senders,
        private PersonLookup $people,
    ) {}

    /**
     * @param  Actor|null  $actor  kdo zprávu do místnosti vkládá; výchozí systém firmy (webhook poskytovatele)
     */
    public function receive(string $companyId, IncomingMessage $message, ?Actor $actor = null): ReceivedMessage
    {
        OutsideTransaction::assert('Inbox::receive');
        $company = Actor::system($companyId);
        $actor ??= $company;

        if ($actor->companyId !== $company->companyId) {
            throw new LogicException('Aktér příjmu zprávy musí být z firmy, které zpráva přišla.');
        }

        try {
            $checked = CompanyContext::run($companyId, fn () => $this->check($companyId, $message));
        } catch (MessageRejected $rejection) {
            return ReceivedMessage::rejected($rejection);
        }

        if ($checked instanceof ReceivedMessage) {
            return $checked;
        }

        $author = $this->senders->personId($actor, $checked, $message->roomPersonId === null ? PersonRole::Customer : null);

        return ReceivedMessage::fromResult($this->actions->run($actor, new ReceiveMessage(
            channel: $message->channel,
            provider: $message->provider,
            providerMessageId: $message->providerMessageId,
            body: $message->body,
            authorPersonId: $author,
            roomPersonId: $message->roomPersonId,
            conversationKey: $message->conversationKey,
            authorKind: $message->authorKind,
        )));
    }

    /**
     * Kontroly bez zápisu: odesílatel ke spárování, nebo hotový výsledek (vyřazený, duplicita).
     *
     * @throws MessageRejected
     */
    private function check(string $companyId, IncomingMessage $message): Sender|ReceivedMessage
    {
        $channel = InboundChecks::channel($message->channel);
        InboundChecks::providerMessageId($message->provider, $message->providerMessageId);
        InboundChecks::authorKind($message->authorKind);

        try {
            Jsonb::encode([
                $message->provider,
                $message->providerMessageId,
                $message->body,
                $message->conversationKey,
            ]);
        } catch (NulInJsonb) {
            throw MessageRejected::nulInInput();
        }

        foreach (['sender_person_id' => $message->senderPersonId, 'room_person_id' => $message->roomPersonId] as $field => $personId) {
            if ($personId !== null && ! $this->people->exists($personId)) {
                throw MessageRejected::unknownPerson($field);
            }
        }

        $sender = $message->senderPersonId !== null
            ? Sender::known($message->senderPersonId)
            : $this->senders->identify($companyId, $channel, $message->senderAddress);

        if ($sender->kind === SenderKind::Excluded) {
            return ReceivedMessage::excluded((string) $sender->excludedBy);
        }

        $stored = InboundChecks::stored($message->provider, $message->providerMessageId, new InboundIdentity(
            $channel->name(),
            $message->authorKind,
            $sender->personId,
            $message->roomPersonId ?? $sender->personId,
            $message->conversationKey,
            $message->body,
        ));

        return $stored !== null ? ReceivedMessage::stored($stored, duplicate: true) : $sender;
    }
}

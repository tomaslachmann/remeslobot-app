<?php

namespace App\Domain\Sms\Drivers\Vonage\Inbound;

use App\Domain\Company\Numbers\InternationalNumber;
use App\Domain\Rooms\IncomingMessage;

/**
 * Příchozí SMS z webhooku Vonage Messages API (`channel=sms`, ověřeno v #17 11. 11. 2026): pole `from`,
 * `to`, `text` a `message_uuid`. Čísla posílá Vonage jako číslice bez `+`. Dlouhou SMS z více částí
 * doručí Vonage jedním webhookem se spojeným textem (`sms.num_messages`, dokumentace Messages API),
 * nic se tu neskládá. Text posílá Messages API v UTF-8 (pole `text`: „The UTF-8 encoded text of the
 * inbound message“, https://developer.vonage.com/en/api/messages); neplatné UTF-8 by skupina `api`
 * odmítla 422 (`RequireValidUtf8`, #920) a Vonage by webhook opakoval.
 */
final readonly class VonageInboundSms
{
    public const string PROVIDER = 'vonage';

    private function __construct(
        public string $messageUuid,
        public string $from,
        public string $to,
        public string $text,
    ) {}

    /**
     * SMS z těla webhooku; `null`, když tělo není příchozí SMS (jiný kanál, chybí pole).
     *
     * @param  array<mixed>  $payload
     */
    public static function fromPayload(array $payload): ?self
    {
        $fields = [];
        foreach (['channel', 'message_uuid', 'from', 'to', 'text'] as $field) {
            $value = $payload[$field] ?? null;
            if (! is_string($value) || ($field !== 'text' && trim($value) === '')) {
                return null;
            }
            $fields[$field] = $value;
        }

        return $fields['channel'] === 'sms' ? new self($fields['message_uuid'], $fields['from'], $fields['to'], $fields['text']) : null;
    }

    /**
     * Zpráva pro `Inbox`: odesílatel v E.164. Odesílatel bez platného čísla (alfanumerický, třeba
     * operátor) zůstane, jak přišel, a `Inbox` ho pošle do místnosti bez člověka; klíč rozhovoru je
     * adresa odesílatele, ať jeho zprávy jsou v jedné místnosti. `roomPersonId` se nepředává: původ
     * z webhooku SMS není prokázaný.
     *
     * @param  string|null  $recipientUserId  člen, kterému číslo parťáka patří ({@see IncomingMessage::$recipientUserId})
     */
    public function toIncomingMessage(?string $recipientUserId): IncomingMessage
    {
        $sender = $this->senderNumber() ?? $this->from;

        return new IncomingMessage(
            channel: 'sms',
            provider: self::PROVIDER,
            providerMessageId: $this->messageUuid,
            body: $this->text,
            senderAddress: $sender,
            conversationKey: $sender,
            recipientUserId: $recipientUserId,
        );
    }

    /** Číslo odesílatele v E.164; `null` u alfanumerického odesílatele nebo neplatného čísla. */
    public function senderNumber(): ?string
    {
        // Jen číslice: libphonenumber by písmena alfanumerického odesílatele převedl na číslice (vanity číslo).
        return ctype_digit(ltrim($this->from, '+')) ? InternationalNumber::e164($this->from) : null;
    }
}

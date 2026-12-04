<?php

namespace App\Domain\Sms\Drivers\Vonage\Status;

use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Receipts\DeliveryReceipt;
use App\Domain\Sms\Drivers\Vonage\Inbound\VonageInboundSms;

/**
 * Stav odeslané SMS z webhooku Vonage Messages API (Message Status, `channel=sms`; dokumentace
 * https://developer.vonage.com/en/api/messages, ověřeno 4. 12. 2026): pole `message_uuid`, `from`
 * (naše číslo parťáka, číslice bez `+`), `status`, `client_ref` (reference pokusu z odeslání, #243)
 * a u nedoručení objekt `error` s číselným kódem v `title`.
 *
 * Stavy SMS jsou podle dokumentace jen `submitted`, `delivered`, `rejected` a `undeliverable`; SMS API
 * DLR `expired`, `failed` a `unknown` Vonage hlásí jako `rejected`. Jiný stav se nezapíše.
 */
final readonly class VonageMessageStatus
{
    /** Stav Vonage → stav odchozí zprávy (§9.4). */
    private const array STATUSES = [
        'submitted' => OutboundStatus::Sent,
        'delivered' => OutboundStatus::Delivered,
        'rejected' => OutboundStatus::Failed,
        'undeliverable' => OutboundStatus::Failed,
    ];

    /** Kód důvodu nedoručení podle stavu Vonage; číselný kód chyby jde jen do logu (`Field::code` číslice nepřipouští). */
    private const array REASONS = [
        'rejected' => 'provider_rejected',
        'undeliverable' => 'provider_undeliverable',
    ];

    private function __construct(
        public string $messageUuid,
        public string $from,
        public string $status,
        public ?string $clientRef,
        /** Číselný kód chyby Vonage (`error.title`, třeba `1240`); jiný tvar se nebere. */
        public ?string $errorCode,
    ) {}

    /**
     * Stav SMS z těla webhooku; `null`, když tělo není stav SMS (jiný kanál, chybí pole).
     *
     * @param  array<mixed>  $payload
     */
    public static function fromPayload(array $payload): ?self
    {
        $fields = [];
        foreach (['channel', 'message_uuid', 'from', 'status'] as $field) {
            $value = $payload[$field] ?? null;
            if (! is_string($value) || trim($value) === '') {
                return null;
            }
            $fields[$field] = $value;
        }
        if ($fields['channel'] !== 'sms') {
            return null;
        }
        $clientRef = $payload['client_ref'] ?? null;
        $error = $payload['error'] ?? null;
        $code = is_array($error) ? ($error['title'] ?? null) : null;

        return new self(
            $fields['message_uuid'],
            $fields['from'],
            $fields['status'],
            is_string($clientRef) && $clientRef !== '' ? $clientRef : null,
            is_string($code) && ctype_digit($code) ? $code : null,
        );
    }

    /** Doručenka k pokusu; `null` bez reference pokusu (SMS s kódem ji nemá) nebo u stavu, který se nezapisuje. */
    public function receipt(): ?DeliveryReceipt
    {
        $status = self::STATUSES[$this->status] ?? null;
        if ($this->clientRef === null || $status === null) {
            return null;
        }

        return new DeliveryReceipt('sms', $this->clientRef, $status, VonageInboundSms::PROVIDER, $this->messageUuid, self::REASONS[$this->status] ?? null);
    }
}

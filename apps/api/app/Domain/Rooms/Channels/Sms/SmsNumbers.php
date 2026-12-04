<?php

namespace App\Domain\Rooms\Channels\Sms;

use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/**
 * Na které číslo člověka jde SMS (#1037). Číslo, ze kterého člověk SMS napsal, vždy (i pevná linka s SMS,
 * třeba VoIP číslo); ostatní (volal z něj, nebo přišlo odjinud) jen podle typu čísla z `libphonenumber`:
 * mobil, nebo „pevná linka nebo mobil“. Žádný vlastní seznam předvoleb.
 *
 * Přednost má identifikátor, ze kterého přišla zpráva, na kterou se odpovídá, když je člověka a jde na něj SMS.
 * Jinak nejstarší číslo člověka, na které SMS jde.
 */
final readonly class SmsNumbers
{
    private const array SMS_TYPES = [PhoneNumberType::MOBILE, PhoneNumberType::FIXED_LINE_OR_MOBILE];

    public function __construct(private SmsChannel $channel) {}

    /** Číslo v E.164, nebo `null`, když člověk žádné číslo, na které jde SMS, nemá. */
    public function of(string $companyId, string $personId, ?string $preferredId): ?string
    {
        return CompanyContext::run($companyId, function () use ($personId, $preferredId): ?string {
            $phones = PersonIdentifier::query()
                ->where('person_id', $personId)
                ->where('type', $this->channel->senderIdentifierType())
                ->orderBy('created_at')->orderBy('id')
                ->pluck('value_normalized', 'id');
            $texted = RoomMessage::query()
                ->where('direction', MessageDirection::Inbound)
                ->where('channel', $this->channel->name())
                ->whereIn('sender_identifier_id', $phones->keys())
                ->distinct()->pluck('sender_identifier_id')->all();
            $reachable = [];
            foreach ($phones as $id => $phone) {
                if (is_string($phone) && (in_array($id, $texted, true) || $this->mobile($phone))) {
                    $reachable[(string) $id] = $phone;
                }
            }

            return $reachable[$preferredId ?? ''] ?? (array_values($reachable)[0] ?? null);
        });
    }

    private function mobile(string $phone): bool
    {
        $numbers = PhoneNumberUtil::getInstance();

        return in_array($numbers->getNumberType($numbers->parse($phone)), self::SMS_TYPES, true);
    }
}

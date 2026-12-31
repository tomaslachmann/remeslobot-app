<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\Context\Dossier\OpenItems\Undelivered\UndeliveredItems;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rules\Authorization\Consent;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Rules;

/** Nedoručená zpráva Báry zákazníkovi (#1592): firma se zákazníkem, zpráva ve zvoleném stavu a co o ní nese složka. */
final class Undelivered
{
    /**
     * Firma se zákazníkem, který psal SMS; s `$email` má zapsaný i e-mail. Dohoda o zprávách je výchozí („sama a dej vědět“),
     * nebo úroveň `$level` pro celou firmu.
     *
     * @return array{0: Company, 1: array{room: string, input: string, person: string}}
     */
    public static function shop(bool $email = true, ?string $level = null): array
    {
        $company = Companies::create('Hájek podlahy');
        $customer = Outbound::customer($company, 'sms');
        if ($email) {
            People::run($company, new AddPersonIdentifier($customer['person'], 'email', 'jan.novak@example.cz'));
        }
        $level === null ? Rules::messagesDefault($company) : Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level, 'area' => 'messages']);

        return [$company, $customer];
    }

    /** Zpráva Báry do místnosti `$room` ve stavu `$status` (doručenka `$reason`); vrátí její ID. */
    public static function message(Company $company, string $room, OutboundStatus $status = OutboundStatus::Failed, ?string $reason = 'undeliverable', string $channel = 'sms'): string
    {
        $message = Outbound::queued($company, Outbound::send($company, $room, new ReminderTemplate, InitiatedBy::Assistant, consent: Consent::Member));
        Dossiers::patchMessage($message->id, ['status' => $status->value, 'status_reason' => $reason, 'channel' => $channel]);

        return $message->id;
    }

    /** @return list<array<string, mixed>> nedoručené zprávy ve složce místnosti */
    public static function items(Company $company, string $room): array
    {
        return Dossiers::of($company, CueSubject::ROOM, $room)['open_items'][UndeliveredItems::NAME] ?? [];
    }
}

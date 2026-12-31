<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Undelivered;

use App\Domain\Assistant\Context\Contact\ContactFact;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Subjects\HistoryEnvelope;
use App\Domain\Assistant\Tools\ReplyCustomer\Unsent\UnsentReplyNotice;
use App\Domain\Assistant\Tools\WriteCustomer\Resend\UndeliveredResend;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Exports\MonthlyPack\MonthlyPackDelivery;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\Undelivered\UndeliveredMessages;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Zprávy, které zákazníkovi nedošly (#1592, story #37 UC-6, {@see UndeliveredMessages}): fakt pro Báru, ne pravidlo. Podnět
 * k zamyšlení dává změna stavu zprávy (`room.message_status_changed` se stavem `failed`, pro všechny kanály); co s tím,
 * rozhodne ona. U každé je, kudy a kdy šla, kód důvodu od poskytovatele (`reason`, třeba `undeliverable`, `email_bounced`),
 * kdo ji napsal (`author`: Bára, nebo řemeslník sám přes „Píšu sám“; původ `initiated_by` to neříká, na pokyn řemeslníka
 * píše i Bára, review #2070 S1), zkrácený text a kanály, kterými jde člověku teď napsat (`reachable_channels`, stejné
 * jméno i zdroj jako ve faktu {@see ContactFact}). Zpráva s odkazem (třeba do portálu) nese druh odkazu (`link`, sloupec
 * `link_kind`; text má jen zástupné místo, odkaz vlastním textem znovu poslat nejde, review #2070 S2). Nedoručená odpověď,
 * o které řemeslník už dostal oznámení od kódu ({@see UnsentReplyNotice}), i nedoručený balík pro účetní ({@see MonthlyPackDelivery}), nese `tradesman_notified` jako změna termínu
 * ve složce (review #2070 S4). Jiným kanálem ji Bára pošle beze změny podle `message_id` ({@see WriteCustomerTool} s polem
 * `resend` a `channel`, {@see UndeliveredResend}); prázdný seznam znamená, že člověku teď nejde napsat nijak.
 */
final readonly class UndeliveredItems implements OpenItemSource
{
    public const string NAME = 'undelivered_message';

    public function __construct(private UndeliveredMessages $undelivered) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $roomId = $focus['room_id'];
        $messages = $roomId === null ? [] : $this->undelivered->since(RoomRedirect::merged($roomId), $now->subDays(Dossier::DAYS), $limit);
        if ($roomId === null || $messages === []) {
            return [];
        }
        $timezone = Company::current()->timezone;
        // Kontakt z kontejneru až při čtení: registr otevřených věcí žije celý běh workeru.
        $reachable = app(PersonContact::class)->ofRoom($roomId)->channels;
        $notified = UnsentReplyNotice::told($messages) + MonthlyPackDelivery::told($messages);

        return array_map(fn (RoomMessage $message): array => [
            'message_id' => $message->id,
            ...($focus['person_id'] === null ? [] : ['person_id' => $focus['person_id']]),
            'channel' => $message->channel,
            'sent_at' => IsoTimeRange::instantIn(HistoryEnvelope::time($message->created_at), $timezone),
            'reason' => $message->status_reason,
            'author' => $message->author_kind->value,
            ...($message->link_kind === null ? [] : ['link' => $message->link_kind]),
            ...Dossier::shortened('body', $message->body),
            'reachable_channels' => $reachable,
            ...(isset($notified[$message->id]) ? ['tradesman_notified' => true] : []),
        ], $messages);
    }
}

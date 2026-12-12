<?php

namespace App\Domain\Rooms\Outbound\FirstContact;

use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Tradesman\AuthorName;
use App\Domain\Rooms\RoomMessage;

/**
 * Představení člověku, který Báře nikdy nepsal (#1591, zakladatel 25. 11. 2026: „se jménem řemeslníka a firmy ve
 * zprávě“): dostane zprávu z čísla, které nezná, tak z ní musí poznat, kdo píše. Jediné místo, které o tom rozhoduje
 * a skládá text; volá ho převzetí odchozí zprávy ({@see ClaimMessage}) stejně jako oznámení AI, takže platí pro
 * každou cestu k zákazníkovi (karta, šablona, Hlídač, „Píšu sám“) a podle původu ani kanálu se nevětví.
 *
 * Představení dluží zpráva do místnosti bez jediné příchozí zprávy, dokud v jejím kanálu zákazníkovi žádná zpráva
 * (kohokoli) neodešla ({@see OutboundStatus::whereReached()}); po odeslání ho další zprávy neopakují, stejně jako
 * oznámení AI. Zpráva parťáka ho nese v oznámení AI („AI asistentka pana Hájka z firmy …“), zpráva, kterou píše
 * řemeslník sám nebo jeho jménem, podpisem „jméno, firma“ na konci. Opakovaný pokus už ho nese z prvního převzetí.
 * Čte ve firmě převzetí.
 */
final readonly class FirstContact
{
    /** Oddělení podpisu od textu zprávy řemeslníka. */
    private const string SIGNATURE_SEPARATOR = "\n\n";

    public function __construct(private CustomerPersonas $personas) {}

    /** Dluží zpráva `$message` představení? Jen při prvním převzetí (opakovaný pokus ho nese z minula). */
    public function owed(RoomMessage $message): bool
    {
        if ($message->dispatched_room_id !== null || $message->ai_disclosure) {
            return false;
        }
        $room = RoomMessage::query()->where('room_id', $message->room_id);

        return ! (clone $room)->where('direction', MessageDirection::Inbound)->exists()
            && ! OutboundStatus::whereReached((clone $room)->where('direction', MessageDirection::Outbound)->where('channel', $message->channel))->exists();
    }

    /** Oznámení AI, které nese i firmu, za kterou parťák píše. */
    public function disclosure(RoomMessage $message): string
    {
        return AiDisclosure::text($this->personas->of($message->company_id), Company::current()->name);
    }

    /**
     * Text zprávy, která představení dluží a oznámení AI nenese (píše ji řemeslník sám nebo jeho jménem): na konci
     * podpis „jméno, firma“ ({@see AuthorName}, stejně jako podpis ve výloze).
     */
    public function signed(RoomMessage $message): string
    {
        return $message->body.self::SIGNATURE_SEPARATOR.AuthorName::of($message).', '.Company::current()->name;
    }
}

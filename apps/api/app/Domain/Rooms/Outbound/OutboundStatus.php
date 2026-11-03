<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Rooms\RoomTimeline;

/**
 * Stav odchozí zprávy (datový model §9.4). Stejné hodnoty hlídá CHECK
 * `room_messages_status_check`; přechody jsou jen tady ({@see self::canMoveTo()}).
 * Stav „nevysloveno“ pro telefon doplní #45.
 */
enum OutboundStatus: string
{
    /** Čeká na konec okna na vrácení, případně tichých hodin. */
    case Queued = 'queued';
    /** Řemeslník ji vrátil dřív, než odešla. */
    case Undone = 'undone';
    /** Předává se poskytovateli. */
    case Dispatching = 'dispatching';
    case Sent = 'sent';
    /** Poskytovatel neodpověděl; nikdy se neposílá znovu naslepo, jen po dohledání nebo souhlasu řemeslníka. */
    case Unknown = 'unknown';
    case Delivered = 'delivered';
    case Read = 'read';
    case Failed = 'failed';
    /** Zahajovaná zpráva před odesláním přestala platit (přeověření), neodešla. */
    case Withdrawn = 'withdrawn';

    /**
     * Stavy, ve kterých zpráva k zákazníkovi nedošla a nedojde. Taková zpráva nenese oznámení
     * AI za další zprávy kanálu ({@see RoomTimeline::assistantWrote()}).
     *
     * @return list<self>
     */
    public static function dropped(): array
    {
        return [self::Undone, self::Withdrawn, self::Failed];
    }

    /** Smí zpráva v tomto stavu přejít do `$next`? */
    public function canMoveTo(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Queued => [self::Undone, self::Dispatching, self::Withdrawn],
            self::Dispatching => [self::Sent, self::Failed, self::Unknown],
            // Znovu do fronty jen po souhlasu řemeslníka (odložený příkaz `resend_message`).
            self::Unknown => [self::Sent, self::Failed, self::Queued],
            self::Sent => [self::Delivered, self::Failed],
            self::Delivered => [self::Read],
            self::Undone, self::Read, self::Failed, self::Withdrawn => [],
        }, true);
    }
}

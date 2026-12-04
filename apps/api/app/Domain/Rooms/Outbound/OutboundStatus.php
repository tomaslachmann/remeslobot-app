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
    /** Neodešla (poskytovatel ji odmítl, nemá kam odejít); kód důvodu od transportu je ve `status_reason`. */
    case Failed = 'failed';
    /** Dispečer ji před odesláním stáhl (přeověření, strop, stáří), neodešla; důvod je ve `status_reason`. */
    case Withdrawn = 'withdrawn';

    /**
     * Stavy, ve kterých zpráva odešla nebo mohla odejít; počítají se do stropu zahajovaných zpráv.
     *
     * @return list<self>
     */
    public static function left(): array
    {
        return [self::Dispatching, self::Sent, self::Unknown, self::Delivered, self::Read];
    }

    /**
     * Stavy, ve kterých zpráva k zákazníkovi nedošla a nedojde; v historii místnosti pro model
     * není ({@see RoomTimeline::before()}).
     *
     * @return list<self>
     */
    public static function dropped(): array
    {
        return [self::Undone, self::Withdrawn, self::Failed];
    }

    /**
     * Stavy zprávy, kterou řemeslník sám vzal zpět; v historii místnosti pro řemeslníka není
     * ({@see RoomTimeline::history()}). Nedoručená a stažená v ní zůstanou se svým stavem.
     *
     * @return list<self>
     */
    public static function retracted(): array
    {
        return [self::Undone];
    }

    /**
     * Stavy, ve kterých zpráva k zákazníkovi odešla. Taková zpráva (a `failed` z doručenky) řekla za další
     * zprávy kanálu, že píše AI ({@see RoomTimeline::assistantReached()}).
     *
     * @return list<self>
     */
    public static function reached(): array
    {
        return [self::Sent, self::Delivered, self::Read];
    }

    /** Smí zpráva v tomto stavu přejít do `$next`? */
    public function canMoveTo(self $next): bool
    {
        return in_array($next, match ($this) {
            // Do `unknown` jen „Vrátit“ u nového pokusu zprávy, o které se neví, jestli došla (#752).
            self::Queued => [self::Undone, self::Dispatching, self::Withdrawn, self::Unknown],
            self::Dispatching => [self::Sent, self::Failed, self::Unknown],
            // Znovu do fronty jen po souhlasu řemeslníka (odložený příkaz `resend_message`).
            self::Unknown => [self::Sent, self::Failed, self::Queued],
            self::Sent => [self::Delivered, self::Failed],
            self::Delivered => [self::Read],
            // Staženou s otázkou řemeslníkovi („Poslat i tak?“) vrátí do fronty jen jeho souhlas.
            self::Withdrawn => [self::Queued],
            self::Undone, self::Read, self::Failed => [],
        }, true);
    }
}

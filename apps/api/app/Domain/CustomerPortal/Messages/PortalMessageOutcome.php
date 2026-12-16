<?php

namespace App\Domain\CustomerPortal\Messages;

use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\PersonRoom;
use App\Domain\Rooms\Outbound\ReachableRoom;
use Carbon\CarbonImmutable;

/**
 * Jak dopadla zpráva zákazníkovi s odkazem do portálu ({@see PortalMessages}, #277): zařazená kanálem `$channel`,
 * nebo neodešla s kódem `$code`. Kód je stálý: vlastní kódy níž, odmítnutí hranice odchozích zpráv
 * (`unreachable_channel`, …), odmítnutí vydání odkazu, nebo stav zařazené zprávy, která k zákazníkovi nedojde
 * (`undone`, `withdrawn`, `failed`, {@see OutboundStatus::dropped()}). Zařazená zpráva, která
 * ještě čeká na ráno, nese `$heldUntil`.
 * Volající z něj skládá větu pro řemeslníka.
 */
final readonly class PortalMessageOutcome
{
    /** Zákazník řekl „nepište mi“. */
    public const string CUSTOMER_REFUSED = 'customer_refused';

    /** Zákazník nemá žádný kontakt ({@see PersonRoom::NO_CONTACT}); pomůže ho zapsat. */
    public const string NO_CONTACT = 'no_contact';

    /**
     * Zákazník kontakt má, ale teď na něj nejde psát ({@see PersonRoom::UNREACHABLE}, #2035); zápis kontaktu nepomůže,
     * odkaz do portálu mu řemeslník pošle sám ({@see PortalLinkSharing}).
     */
    public const string UNREACHABLE = 'unreachable';

    /** Kód zprávy podle důvodu {@see ReachableRoom::refusalOf()}: jedna definice rozlišení, tady jen jméno kódu. */
    public const array OF_PERSON_REFUSAL = [
        PersonRoom::NO_CONTACT => self::NO_CONTACT,
        PersonRoom::UNREACHABLE => self::UNREACHABLE,
    ];

    /**
     * Karta vznikla bez kanálu (zákazníkovi nebylo kudy psát), ale při souhlasu už psát jde. Zpráva se neposílá:
     * řemeslník schválil kartu, která odeslání neslibovala; věta souhlasu jen nesmí říct, že kontakt chybí (#1447).
     */
    public const string REACHABLE_SINCE_CARD = 'reachable_since_card';

    /** Odeslání spadlo na chybě (výjimka); vystavení dokladu tím netrpí, stopa je v logu chyb. */
    public const string SEND_FAILED = 'send_failed';

    private function __construct(public ?string $channel, public ?string $code, public ?CarbonImmutable $heldUntil = null) {}

    public static function sent(string $channel, ?CarbonImmutable $heldUntil = null): self
    {
        return new self($channel, null, $heldUntil);
    }

    public static function unsent(string $code): self
    {
        return new self(null, $code);
    }
}

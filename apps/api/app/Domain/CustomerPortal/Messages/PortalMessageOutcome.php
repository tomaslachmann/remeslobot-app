<?php

namespace App\Domain\CustomerPortal\Messages;

/**
 * Jak dopadla zpráva zákazníkovi s odkazem do portálu ({@see PortalMessages}, #277): zařazená kanálem `$channel`,
 * nebo neodešla s kódem `$code`. Kód je stálý: vlastní kódy níž, odmítnutí hranice odchozích zpráv
 * (`unreachable_channel`, …) nebo odmítnutí vydání odkazu. Volající z něj skládá větu pro řemeslníka.
 */
final readonly class PortalMessageOutcome
{
    /** Zákazník řekl „nepište mi“. */
    public const string CUSTOMER_REFUSED = 'customer_refused';

    /** Zákazník nemá místnost ani kanál, kterým mu jde teď psát. */
    public const string NO_CONTACT = 'no_contact';

    /** Odeslání spadlo na chybě (výjimka); vystavení dokladu tím netrpí, stopa je v logu chyb. */
    public const string SEND_FAILED = 'send_failed';

    private function __construct(public ?string $channel, public ?string $code) {}

    public static function sent(string $channel): self
    {
        return new self($channel, null);
    }

    public static function unsent(string $code): self
    {
        return new self(null, $code);
    }
}

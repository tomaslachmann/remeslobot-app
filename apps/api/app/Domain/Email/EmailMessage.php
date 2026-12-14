<?php

namespace App\Domain\Email;

use App\Domain\Rooms\Channels\OutgoingMessage;

/**
 * Odchozí e-mail, jak ho dostane ovladač ({@see Drivers\EmailDriver}): z adresy parťáka na adresu člověka, předmět,
 * text zprávy a reference pokusu, podle které se páruje událost poskytovatele (#1594).
 *
 * TODO(#2006): podoba e-mailu (předmět podle zprávy, podpis parťáka u jeho zpráv); vlákno přijde s #242.
 */
final readonly class EmailMessage
{
    public function __construct(
        public string $companyId,
        public string $from,
        public string $to,
        /** Předmět e-mailu; zatím jeden neutrální z `email.subject`. */
        public string $subject,
        public string $text,
        /** Reference pokusu odchozí zprávy ({@see OutgoingMessage::$reference}). */
        public string $reference,
    ) {}
}

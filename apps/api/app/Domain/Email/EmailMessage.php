<?php

namespace App\Domain\Email;

use App\Domain\Rooms\Channels\Email\EmailSubject;
use App\Domain\Rooms\Channels\OutgoingMessage;

/**
 * Odchozí e-mail, jak ho dostane ovladač ({@see Drivers\EmailDriver}): z adresy parťáka na adresu člověka, předmět,
 * text zprávy a reference pokusu, podle které se páruje událost poskytovatele (#1594).
 *
 * TODO(#242): vlákno (Message-ID příchozího e-mailu, Reply-To).
 */
final readonly class EmailMessage
{
    public function __construct(
        public string $companyId,
        public string $from,
        public string $to,
        /** Předmět e-mailu; pevný s názvem firmy ({@see EmailSubject}). */
        public string $subject,
        public string $text,
        /** Reference pokusu odchozí zprávy ({@see OutgoingMessage::$reference}). */
        public string $reference,
    ) {}
}

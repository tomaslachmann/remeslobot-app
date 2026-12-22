<?php

namespace App\Domain\Email;

use App\Domain\Rooms\Channels\OutgoingMessage;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

/**
 * Odchozí e-mail, jak ho dostane ovladač ({@see Drivers\EmailDriver}): z adresy parťáka na adresu člověka, předmět,
 * text zprávy, reference pokusu, podle které se páruje událost poskytovatele (#1594), a přílohy (#2036).
 *
 * TODO(#242): vlákno (Message-ID příchozího e-mailu, Reply-To).
 */
final readonly class EmailMessage
{
    public function __construct(
        /** Firma, které zpráva patří; `null` u systémového e-mailu ({@see self::system()}). */
        public ?string $companyId,
        public string $from,
        public string $to,
        /** Předmět e-mailu: o čem zpráva je (skládá ho `Rooms\Channels\Email\EmailSubject`). */
        public string $subject,
        public string $text,
        /** Reference pokusu odchozí zprávy ({@see OutgoingMessage::$reference}). */
        public string $reference,
        /** @var list<EmailAttachment> přílohy (PDF nabídky, #2036); bez přílohy prázdné */
        public array $attachments = [],
    ) {}

    /**
     * E-mail Remeslobota samotného, ne firmy (kód při registraci, #210): odesílatel je z `email.system_from`
     * a událost poskytovatele se k žádné zprávě nepáruje.
     */
    public static function system(string $to, string $subject, string $text): self
    {
        return new self(null, Config::string('email.system_from'), $to, $subject, $text, (string) Str::uuid7());
    }
}

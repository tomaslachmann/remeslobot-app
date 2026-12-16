<?php

namespace App\Domain\Email;

/**
 * Příloha odchozího e-mailu (#2036): jméno souboru, jak ho uvidí příjemce, typ obsahu a bajty. Skládá ji
 * `Rooms\Channels\Email\EmailAttachments` z modulu šablony; ovladač ji jen předá poskytovateli.
 */
final readonly class EmailAttachment
{
    public function __construct(public string $fileName, public string $contentType, public string $content) {}
}

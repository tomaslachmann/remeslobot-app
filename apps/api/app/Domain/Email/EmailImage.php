<?php

namespace App\Domain\Email;

/**
 * Obrázek v těle odchozího e-mailu (#1595; platební QR faktury): PNG vložený přímo do zprávy, ne příloha ke stažení.
 * Skládá ho `Rooms\Channels\Email\EmailImages` z modulu šablony; tělo s obrázkem dá {@see EmailMessage::html()}
 * a ovladač ho poskytovateli jen předá.
 */
final readonly class EmailImage
{
    public const string CONTENT_TYPE = 'image/png';

    /**
     * @param  string  $contentId  jméno, kterým se na obrázek odkazuje tělo zprávy (`cid:`), jedinečné ve zprávě
     * @param  string  $fileName  jméno souboru, jak ho uvidí klient, který obrázek ukáže jako přílohu
     * @param  string  $content  bajty PNG
     * @param  string  $alt  co obrázek je, pro čtečku a klienta, který obrázky neukazuje
     */
    public function __construct(public string $contentId, public string $fileName, public string $content, public string $alt) {}
}

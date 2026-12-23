<?php

namespace App\Domain\Email;

use App\Domain\Rooms\Channels\OutgoingMessage;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

/**
 * Odchozí e-mail, jak ho dostane ovladač ({@see Drivers\EmailDriver}): z adresy parťáka na adresu člověka, předmět,
 * text zprávy, reference pokusu, podle které se páruje událost poskytovatele (#1594), přílohy (#2036) a obrázky v těle
 * (#1595). Text je vždy celá zpráva; tělo s obrázky ({@see self::html()}) je navíc, pro klienta, který je ukáže.
 *
 * TODO(#242): vlákno (Message-ID příchozího e-mailu, Reply-To).
 */
final readonly class EmailMessage
{
    /** Šířka obrázku v těle v bodech: QR se dá vyfotit z monitoru a vejde se na telefon. */
    private const int IMAGE_WIDTH = 220;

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
        /** @var list<EmailImage> obrázky v těle (platební QR faktury, #1595); bez obrázku prázdné */
        public array $images = [],
    ) {}

    /**
     * Tělo zprávy s obrázky: tentýž text (řádky zůstávají řádky) a pod ním každý obrázek s popisem; `null`, když zpráva
     * obrázek nemá a odchází jen jako text. Text je escapovaný, nic z něj se nevykládá jako značky; jen adresa
     * (`http`, `https`) je odkaz, protože v těle HTML ji klient sám odkazem udělat nemusí ({@see self::linked()}).
     */
    public function html(): ?string
    {
        if ($this->images === []) {
            return null;
        }
        $images = array_map(
            fn (EmailImage $image): string => '<p><img src="cid:'.e($image->contentId).'" alt="'.e($image->alt).'" width="'.self::IMAGE_WIDTH.'"></p>',
            $this->images,
        );

        return '<p>'.nl2br(self::linked($this->text), false).'</p>'.implode('', $images);
    }

    /**
     * Escapovaný text, ve kterém je každá adresa odkazem na sebe. Adresa je strukturovaný identifikátor: text se dělí
     * jen na mezerách a koncích řádků a kus je adresa, když ho tak pozná {@see Str::isUrl()}; jazyk se tu nečte.
     * Adresa slepená s interpunkcí (tečka hned za ní) odkazem není a zůstane textem.
     */
    private static function linked(string $text): string
    {
        $parts = preg_split('/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];

        return implode('', array_map(
            fn (string $part): string => Str::isUrl($part, ['http', 'https']) ? '<a href="'.e($part).'">'.e($part).'</a>' : e($part),
            $parts,
        ));
    }

    /** Zpráva bez příloh a obrázků: co odejde, když poskytovatel zprávu s nimi odmítne. */
    public function plain(): self
    {
        return new self($this->companyId, $this->from, $this->to, $this->subject, $this->text, $this->reference);
    }

    /**
     * E-mail Remeslobota samotného, ne firmy (kód při registraci, #210): odesílatel je z `email.system_from`
     * a událost poskytovatele se k žádné zprávě nepáruje.
     */
    public static function system(string $to, string $subject, string $text): self
    {
        return new self(null, Config::string('email.system_from'), $to, $subject, $text, (string) Str::uuid7());
    }
}

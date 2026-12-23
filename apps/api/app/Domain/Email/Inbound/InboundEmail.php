<?php

namespace App\Domain\Email\Inbound;

use App\Domain\Rooms\IncomingMessage;

/**
 * Příchozí e-mail, jak ho z webhooku přečte poskytovatel ({@see Providers\InboundEmailProvider}), nezávisle na jeho tvaru.
 *
 * Znak NUL, který databáze nepřijme, se vynechá, ať kvůli němu e-mail nezmizí.
 *
 * Vlákno ({@see self::$internetMessageId}, {@see self::$references}) jsou strukturované identifikátory hlaviček
 * `Message-ID` a `References` (RFC 5322, `<…@…>`): hodnota v jiném tvaru se zahodí, ať se do hlaviček odpovědi nedostane
 * nic, co tam odesílatel podstrčil. Přílohy jsou jen obsah; jméno ani typ od odesílatele se nikam nepřebírá, typ pozná
 * úložiště z obsahu.
 */
final readonly class InboundEmail
{
    /** Nejvíc znaků zprávy i se značkou zkrácení; stejný strop jako zpráva psaná z aplikace a z výlohy. */
    public const int MAX_BODY = 10000;

    /** Poslední řádek zprávy zkrácené na {@see self::MAX_BODY}. */
    public const string SHORTENED = '[E-mail byl delší, zbytek tu chybí.]';

    /** Celá zpráva e-mailu bez předmětu a textu, který nese aspoň jednu přílohu (#242). */
    public const string ATTACHMENT_ONLY = '[E-mail bez textu, jen s přílohou.]';

    /** Délka sloupce `room_messages.provider_message_id`. */
    private const int MAX_MESSAGE_ID = 255;

    /** Nejvíc identifikátorů v `References`; z delšího řetězu zůstane první zpráva vlákna a poslední (RFC 5322, §3.6.4). */
    private const int MAX_REFERENCES = 20;

    /** Tvar identifikátoru zprávy `<…>`: uvnitř jen tisknutelné ASCII bez mezer a lomených závorek (RFC 5322, §3.6.4). */
    private const string MESSAGE_ID_SHAPE = '/^<[\x21-\x3B\x3D\x3F-\x7E]{1,250}>$/';

    /** ID zprávy u poskytovatele; delší než {@see self::MAX_MESSAGE_ID} zastoupí jeho otisk. */
    public string $messageId;

    public string $from;

    /** Předmět na prvním řádku a pod ním text; prázdné, když e-mail nemá předmět, text ani přílohu. */
    public string $body;

    /** Předmět e-mailu, jak ho napsal odesílatel; odpověď z něj skládá „Re: …“. */
    public string $subject;

    /** Hlavička `Message-ID` e-mailu; `null`, když chybí nebo nemá tvar identifikátoru. */
    public ?string $internetMessageId;

    /** Identifikátory z `References` oddělené mezerou (starší zprávy vlákna); prázdné, když žádné nejsou. */
    public string $references;

    /**
     * @param  string  $messageId  opakované doručení má stejné
     * @param  string  $from  adresa odesílatele bez jména
     * @param  list<string>  $recipients  adresy, na které poskytovatel e-mail přijal (obálka), ne hlavička `To`: tu píše
     *                                    odesílatel a skrytá kopie v ní není
     * @param  string  $text  tělo jako prostý text
     * @param  bool  $senderAuthenticated  poskytovatel ověřil, že e-mail opravdu poslala doména z `From:` (DMARC); bez
     *                                     verdiktu `false`
     * @param  bool  $automatic  e-mail poslal stroj ({@see AutomaticEmail::is()})
     * @param  string  $internetMessageId  hlavička `Message-ID`
     * @param  string  $references  hlavička `References`
     * @param  list<string>  $attachments  obsah příloh (bajty), v pořadí z e-mailu
     */
    public function __construct(
        public string $provider,
        string $messageId,
        string $from,
        public array $recipients,
        string $subject,
        string $text,
        public bool $senderAuthenticated,
        public bool $automatic,
        string $internetMessageId = '',
        string $references = '',
        public array $attachments = [],
    ) {
        $id = trim($messageId);
        $this->messageId = mb_strlen($id) > self::MAX_MESSAGE_ID ? hash('sha256', $id) : $id;
        $this->from = trim(self::withoutNul($from));
        $this->subject = trim(self::withoutNul($subject));
        $body = self::compose($this->subject, self::withoutNul($text));
        $this->body = $body === '' && $attachments !== [] ? self::ATTACHMENT_ONLY : $body;
        // Celá hlavička musí být jeden identifikátor: hodnota, za kterou odesílatel něco přidal, se nebere vůbec.
        $this->internetMessageId = preg_match(self::MESSAGE_ID_SHAPE, trim($internetMessageId)) === 1 ? trim($internetMessageId) : null;
        $ids = self::messageIds($references);
        $this->references = implode(' ', count($ids) > self::MAX_REFERENCES ? [$ids[0], ...array_slice($ids, 1 - self::MAX_REFERENCES)] : $ids);
    }

    /**
     * Zpráva pro `Inbox`. Odesílatele předá jen u e-mailu, který poslal člověk z ověřené adresy: `From:` se dá podvrhnout
     * a cizí člověk by psal do místnosti zákazníka. Neověřený a automatický e-mail jde do místnosti bez člověka, odkud
     * odpověď nemá kam odejít, takže si Bára s automatem nepíše. Stejně dopadne neplatná adresa. Klíč rozhovoru je adresa
     * odesílatele, ať jeho zprávy jsou v jedné místnosti.
     */
    public function toIncomingMessage(): IncomingMessage
    {
        return new IncomingMessage(
            channel: 'email',
            provider: $this->provider,
            providerMessageId: $this->messageId,
            body: $this->body,
            senderAddress: $this->senderAuthenticated && ! $this->automatic ? $this->from : null,
            conversationKey: mb_strtolower($this->from),
        );
    }

    /**
     * Předmět nese první řádek: zákazník často napíše to podstatné jen do něj a příchozí zpráva pro něj vlastní pole nemá.
     */
    private static function compose(string $subject, string $text): string
    {
        $body = implode("\n\n", array_filter([$subject, trim($text) === '' ? '' : $text], fn (string $part) => $part !== ''));
        if (mb_strlen($body) <= self::MAX_BODY) {
            return $body;
        }
        $marker = "\n\n".self::SHORTENED;

        return mb_substr($body, 0, self::MAX_BODY - mb_strlen($marker)).$marker;
    }

    /** @return list<string> identifikátory zpráv z hodnoty hlavičky, jen ty ve tvaru {@see self::MESSAGE_ID_SHAPE} */
    private static function messageIds(string $header): array
    {
        $ids = preg_split('/\s+/', trim($header), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($ids, fn (string $id): bool => preg_match(self::MESSAGE_ID_SHAPE, $id) === 1));
    }

    private static function withoutNul(string $value): string
    {
        return str_replace("\0", '', $value);
    }
}

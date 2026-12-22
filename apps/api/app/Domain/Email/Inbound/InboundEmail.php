<?php

namespace App\Domain\Email\Inbound;

use App\Domain\Rooms\IncomingMessage;

/**
 * Příchozí e-mail, jak ho z webhooku přečte poskytovatel ({@see Providers\InboundEmailProvider}), nezávisle na jeho tvaru.
 *
 * Znak NUL, který databáze nepřijme, se vynechá, ať kvůli němu e-mail nezmizí.
 */
final readonly class InboundEmail
{
    /** Nejvíc znaků zprávy i se značkou zkrácení; stejný strop jako zpráva psaná z aplikace a z výlohy. */
    public const int MAX_BODY = 10000;

    /** Poslední řádek zprávy zkrácené na {@see self::MAX_BODY}. */
    public const string SHORTENED = '[E-mail byl delší, zbytek tu chybí.]';

    /** Délka sloupce `room_messages.provider_message_id`. */
    private const int MAX_MESSAGE_ID = 255;

    /** ID zprávy u poskytovatele; delší než {@see self::MAX_MESSAGE_ID} zastoupí jeho otisk. */
    public string $messageId;

    public string $from;

    /** Předmět na prvním řádku a pod ním text; prázdné, když e-mail nemá ani jedno. */
    public string $body;

    /**
     * @param  string  $messageId  opakované doručení má stejné
     * @param  string  $from  adresa odesílatele bez jména
     * @param  list<string>  $recipients  adresy, na které poskytovatel e-mail přijal (obálka), ne hlavička `To`: tu píše
     *                                    odesílatel a skrytá kopie v ní není
     * @param  string  $text  tělo jako prostý text
     * @param  bool  $senderAuthenticated  poskytovatel ověřil, že e-mail opravdu poslala doména z `From:` (DMARC); bez
     *                                     verdiktu `false`
     * @param  bool  $automatic  e-mail poslal stroj ({@see AutomaticEmail::is()})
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
    ) {
        $id = trim($messageId);
        $this->messageId = mb_strlen($id) > self::MAX_MESSAGE_ID ? hash('sha256', $id) : $id;
        $this->from = trim(self::withoutNul($from));
        $this->body = self::compose(trim(self::withoutNul($subject)), self::withoutNul($text));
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

    private static function withoutNul(string $value): string
    {
        return str_replace("\0", '', $value);
    }
}

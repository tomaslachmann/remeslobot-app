<?php

namespace App\Domain\Email\Inbound;

use App\Domain\Rooms\IncomingMessage;

/**
 * Příchozí e-mail, jak ho z webhooku přečte poskytovatel ({@see Providers\InboundEmailProvider}), nezávisle na jeho tvaru.
 */
final readonly class InboundEmail
{
    /**
     * @param  string  $messageId  ID zprávy u poskytovatele; opakované doručení má stejné
     * @param  string  $from  adresa odesílatele bez jména
     * @param  list<string>  $recipients  adresy, na které poskytovatel e-mail přijal (obálka), ne hlavička `To`: tu píše
     *                                    odesílatel a skrytá kopie v ní není
     * @param  string  $text  tělo jako prostý text
     */
    public function __construct(
        public string $provider,
        public string $messageId,
        public string $from,
        public array $recipients,
        public string $subject,
        public string $text,
    ) {}

    /**
     * Zpráva pro `Inbox`. Neplatná adresa odesílatele zůstane, jak přišla, a `Inbox` ji pošle do místnosti bez člověka;
     * klíč rozhovoru je adresa odesílatele, ať jeho zprávy jsou v jedné místnosti. `roomPersonId` se nepředává: hlavička
     * `From:` se dá podvrhnout, původ prokázaný není.
     */
    public function toIncomingMessage(): IncomingMessage
    {
        return new IncomingMessage(
            channel: 'email',
            provider: $this->provider,
            providerMessageId: $this->messageId,
            body: $this->body(),
            senderAddress: $this->from,
            conversationKey: mb_strtolower(trim($this->from)),
        );
    }

    /**
     * Předmět na prvním řádku a pod ním text: zákazník často napíše to podstatné jen do předmětu a příchozí zpráva pro
     * něj vlastní pole nemá. Bez předmětu jen text, bez textu jen předmět.
     */
    private function body(): string
    {
        $subject = trim($this->subject);
        if ($subject === '') {
            return $this->text;
        }

        return trim($this->text) === '' ? $subject : "{$subject}\n\n{$this->text}";
    }
}

<?php

namespace App\Domain\Rooms\Channels\Email\Thread;

use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Vlákno, do kterého patří odchozí e-mail (#242): e-mail zákazníka, na který zpráva odpovídá (`reply_to_id`). Odpověď
 * nese jeho identifikátor v `In-Reply-To` a celý řetěz v `References` (RFC 5322, §3.6.4) a předmět „Re: …“, takže ji
 * poštovní klient zařadí pod zákazníkův e-mail. Zpráva, která na e-mail neodpovídá (zahájená parťákem, odpověď na SMS),
 * vlákno nemá a začíná nové. Identifikátory prošly při příjmu kontrolou tvaru (`InboundEmail`).
 */
final readonly class EmailThread
{
    /** Předpona předmětu odpovědi (RFC 5322, §3.6.5). */
    private const string REPLY_PREFIX = 'Re: ';

    private function __construct(private string $messageId, private ?string $references, private ?string $subject) {}

    /** Vlákno odchozí zprávy `$messageId` firmy `$companyId`; `null`, když neodpovídá na e-mail s identifikátorem. */
    public static function of(string $companyId, string $messageId): ?self
    {
        return CompanyContext::run($companyId, function () use ($messageId): ?self {
            $replyTo = RoomMessage::query()->whereKey($messageId)->value('reply_to_id');
            $answered = is_string($replyTo) ? RoomMessage::query()->whereKey($replyTo)->where('direction', MessageDirection::Inbound)->first() : null;
            if ($answered === null || $answered->email_message_id === null) {
                return null;
            }

            return new self($answered->email_message_id, $answered->email_references, $answered->subject);
        });
    }

    /**
     * Hlavičky vlákna odpovědi.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        return ['In-Reply-To' => $this->messageId, 'References' => trim($this->references.' '.$this->messageId)];
    }

    /** Předmět odpovědi „Re: {předmět zákazníka}“; `null`, když zákazník předmět nenapsal. Druhé „Re:“ se nepřidává. */
    public function subject(): ?string
    {
        if ($this->subject === null) {
            return null;
        }

        return stripos($this->subject, trim(self::REPLY_PREFIX)) === 0 ? $this->subject : self::REPLY_PREFIX.$this->subject;
    }
}

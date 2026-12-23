<?php

namespace App\Domain\Rooms\EmailThreads;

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
    /**
     * Nejvíc znaků hodnoty `References`: SES bere hodnotu hlavičky do 995 znaků. Delší řetěz se krátí podle
     * RFC 5322 (§3.6.4): zůstane první zpráva vlákna a co nejvíc posledních.
     */
    public const int MAX_REFERENCES_LENGTH = 900;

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
        $ids = [...explode(' ', (string) $this->references), $this->messageId];
        $ids = array_values(array_filter($ids, fn (string $id): bool => $id !== ''));
        while (count($ids) > 2 && strlen(implode(' ', $ids)) > self::MAX_REFERENCES_LENGTH) {
            array_splice($ids, 1, 1);
        }

        return ['In-Reply-To' => $this->messageId, 'References' => count($ids) === 2 && strlen(implode(' ', $ids)) > self::MAX_REFERENCES_LENGTH ? $this->messageId : implode(' ', $ids)];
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

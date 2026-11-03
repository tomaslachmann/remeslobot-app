<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;

/**
 * Hranice {@see CustomerOutbox} zprávu neposlala, protože není kam odpovědět: vstup, na který
 * odpovídá, zmizel (výmaz člověka, #73, smaže všechny jeho zprávy), nebo místnost nemá žádnou
 * příchozí zprávu; nebo obsah nejde složit do textu ({@see OutboundContent::text()}).
 * Odmítnutí je výsledek se stálým kódem v záznamu příkazu, ne výjimka, takže volající (tah,
 * exekutor návrhů) dopadne jako u každého jiného odmítnutí a nic nezasekne.
 */
final readonly class RefuseOutbound implements Action
{
    public const string INPUT_GONE = 'input_gone';

    public const string NO_REPLY_CHANNEL = 'no_reply_channel';

    private function __construct(
        public string $roomId,
        public ?string $replyTo,
        public string $code,
        public ?string $reason = null,
    ) {}

    /** Kód podle toho, jestli zpráva odpovídá na konkrétní vstup (ten zmizel), nebo na místnost. */
    public static function nowhere(string $roomId, ?string $replyTo): self
    {
        return new self($roomId, $replyTo, $replyTo === null ? self::NO_REPLY_CHANNEL : self::INPUT_GONE);
    }

    /** Obsah zprávy nejde složit; kód a důvod jsou z odmítnutí obsahu. */
    public static function content(string $roomId, ?string $replyTo, Rejection $rejection): self
    {
        return new self($roomId, $replyTo, $rejection->reasonCode, $rejection->getMessage());
    }

    public function handle(ActionContext $context): array
    {
        throw new Rejection($this->code, $this->reason ?? 'Zprávu zákazníkovi není kam poslat: vstup, na který odpovídá, nebo příchozí zpráva místnosti chybí.');
    }
}

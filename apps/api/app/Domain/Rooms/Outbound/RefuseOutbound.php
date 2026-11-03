<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;

/**
 * Hranice {@see CustomerOutbox} zprávu neposlala, protože není kam odpovědět: vstup, na který
 * odpovídá, zmizel (výmaz člověka, #73, smaže všechny jeho zprávy), nebo místnost nemá žádnou
 * příchozí zprávu. Odmítnutí je výsledek se stálým kódem v záznamu příkazu, ne výjimka, takže
 * volající (tah, exekutor návrhů) dopadne jako u každého jiného odmítnutí a nic nezasekne.
 */
final readonly class RefuseOutbound implements Action
{
    public const string INPUT_GONE = 'input_gone';

    public const string NO_REPLY_CHANNEL = 'no_reply_channel';

    private function __construct(
        public string $roomId,
        public ?string $replyTo,
        public string $code,
    ) {}

    /** Kód podle toho, jestli zpráva odpovídá na konkrétní vstup (ten zmizel), nebo na místnost. */
    public static function nowhere(string $roomId, ?string $replyTo): self
    {
        return new self($roomId, $replyTo, $replyTo === null ? self::NO_REPLY_CHANNEL : self::INPUT_GONE);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        throw new Rejection($this->code, 'Zprávu zákazníkovi není kam poslat: vstup, na který odpovídá, nebo příchozí zpráva místnosti chybí.');
    }
}

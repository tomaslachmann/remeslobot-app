<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Rooms\ReturnedAssignment;

/**
 * Hranice {@see CustomerOutbox} zprávu neposlala, protože není kam odpovědět: vstup, na který
 * odpovídá, zmizel (výmaz člověka, #73, smaže všechny jeho zprávy), nebo místnost nemá žádnou
 * příchozí zprávu; nebo obsah nejde složit do textu ({@see OutboundContent::text()}).
 * Odmítnutí je výsledek se stálým kódem v záznamu příkazu, ne výjimka, takže volající (tah,
 * exekutor návrhů) dopadne jako u každého jiného odmítnutí a nic nezasekne.
 */
final readonly class RefuseOutbound implements Action, Free
{
    public const string INPUT_GONE = 'input_gone';

    /** Odpověď tahu, který předběhlo vrácení přiřazení: psal ji nad zprávami, které v místnosti nezůstaly (#692). */
    public const string ASSIGNMENT_RETURNED = ReturnedAssignment::REFUSED;

    /**
     * Místnost bez člověka mezitím dostala člověka (přiřazení mezi čtením zákazníka a zámkem místnosti, #1113): zpráva
     * by držela místnost dřív než člověka, obráceně než sloučení lidí, a neodejde.
     */
    public const string ROOM_ASSIGNED = 'room_assigned_meanwhile';

    public const string NO_REPLY_CHANNEL = 'no_reply_channel';

    public const string SPOKEN_IN_CALL = 'spoken_in_call';

    public const string UNKNOWN_CHANNEL = 'unknown_channel';

    public const string UNREACHABLE_CHANNEL = 'unreachable_channel';

    /** Klíč záznamu odmítnutí: klíč zprávy patří portu (#36) a jeho záznamu příkazu. */
    public static function key(string $idempotencyKey): string
    {
        return "{$idempotencyKey}:refused";
    }

    private function __construct(
        public string $roomId,
        public ?string $replyTo,
        public string $code,
        public ?string $reason = null,
    ) {}

    /** Kód podle toho, jestli zpráva odpovídá na konkrétní vstup (ten zmizel), nebo na místnost. */
    public static function nowhere(string $roomId, ?string $replyTo): self
    {
        return $replyTo === null
            ? new self($roomId, null, self::NO_REPLY_CHANNEL)
            : new self($roomId, $replyTo, self::INPUT_GONE, 'Zpráva od zákazníka, na kterou odpověď navazovala, už tu není.');
    }

    /**
     * Odpověď tahu na hovor se říká v hovoru, ne SMS s oknem na vrácení (rozhodnutí zakladatele
     * 3. 11. 2026: „Řekne to v hovoru, vzkaz předá“), a odpověď, o kterou si zákazník řekl
     * hovorem („zavolejte mi“), je hovor. Šev pro #45: modul hovoru ji řekne sám.
     */
    public static function spoken(string $roomId, ?string $replyTo): self
    {
        return new self($roomId, $replyTo, self::SPOKEN_IN_CALL, 'Odpověď na hovor se říká v hovoru a písemně se neposílá.');
    }

    /** Kanál, o který si zákazník řekl, aplikace nezná. */
    public static function unknownChannel(string $roomId, ?string $replyTo, string $channel): self
    {
        return new self($roomId, $replyTo, self::UNKNOWN_CHANNEL, "Kanál {$channel} neexistuje.");
    }

    /**
     * Kanálem zákazníka teď nejde doručit (není odeslání, nebo nemá kam poslat): řemeslník, který
     * píše sám, ho dostane jen z nabídky ({@see CustomerOutbox::offer()}, #180).
     */
    public static function unreachable(string $roomId, ?string $replyTo, string $channel): self
    {
        return new self($roomId, $replyTo, self::UNREACHABLE_CHANNEL, "Kanálem {$channel} teď zprávu zákazníkovi doručit nejde.");
    }

    /** Obsah zprávy nejde složit; kód a důvod jsou z odmítnutí obsahu. */
    public static function content(string $roomId, ?string $replyTo, Rejection $rejection): self
    {
        return new self($roomId, $replyTo, $rejection->reasonCode, $rejection->getMessage());
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        throw new Rejection($this->code, $this->reason ?? 'Zákazníkovi není kam napsat, žádná jeho zpráva tu není.');
    }
}

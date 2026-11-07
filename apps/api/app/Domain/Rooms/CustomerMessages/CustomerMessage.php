<?php

namespace App\Domain\Rooms\CustomerMessages;

/**
 * Kdo a co chtěl: příchozí zpráva s člověkem, který ji napsal. `text` je od zákazníka, je to
 * nedůvěryhodný obsah a osobní údaj; do modelu smí jen jako data se zdrojem. `truncated` říká, že
 * je zkrácený ({@see CustomerMessages::MAX_LENGTH}); celá zpráva je v historii místnosti.
 */
final readonly class CustomerMessage
{
    public function __construct(
        public string $roomId,
        public ?string $originRoomId,
        public ?string $customer,
        public ?string $customerShort,
        public string $text,
        public bool $truncated,
    ) {}

    /**
     * Patří zpráva do místnosti `$roomId`? Přesunutá zpráva patří do své původní i do té, kde je
     * teď, takže návrh z místnosti před přiřazením ji pozná.
     */
    public function isIn(string $roomId): bool
    {
        return $this->roomId === $roomId || $this->originRoomId === $roomId;
    }
}

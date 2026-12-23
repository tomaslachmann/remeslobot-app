<?php

namespace App\Domain\Rooms\CustomerMessages;

use App\Domain\Quarantine\Extraction;
use Carbon\CarbonImmutable;

/**
 * Kdo a co chtěl: příchozí zpráva se zákazníkem. `text` je od zákazníka, je to
 * nedůvěryhodný obsah a osobní údaj; do modelu smí jen jako data se zdrojem. `truncated` říká, že
 * je zkrácený ({@see CustomerMessages::MAX_LENGTH}); celá zpráva je v historii místnosti. `channel` je
 * kanál místnosti, kterým zpráva přišla: zdroj textu pro model (#644) a kanál na kartě předání
 * (#674). `receivedAt` je okamžik, kdy zpráva přišla (`room_messages.created_at`).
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
        public string $channel,
        public CarbonImmutable $receivedAt,
        /** Co ze zprávy vzala karanténa (#105); `null` u kanálu bez karantény. */
        public ?Extraction $quarantine = null,
        /** @var array{name?: string, person_id: string}|null Kdo zprávu napsal, když to nebyl člověk místnosti (kontaktní osoba, #137) */
        public ?array $writtenBy = null,
    ) {}

    /**
     * Kdo a co chtěl jako data pro model se zdrojem (kanál), stejně jako historie místnosti: text
     * zákazníka je nedůvěryhodný obsah, do modelu jde jen takhle (čekající i vyřízené karty, #644, #805).
     * Zpráva z karantény nese její příznak (přečtená, podezření), bez údajů z textu (#105). Zpráva kontaktní osoby nese
     * i `written_by`, ať Bára ví, komu patří odpověď (#137).
     *
     * @return array{source: string, customer?: string, written_by?: array{name?: string, person_id: string}, text: string, truncated?: true, quarantine?: array{status: string, injection_suspected?: bool}}
     */
    public function forModel(): array
    {
        return [
            'source' => $this->channel,
            ...($this->customer === null ? [] : ['customer' => $this->customer]),
            ...($this->writtenBy === null ? [] : ['written_by' => $this->writtenBy]),
            'text' => $this->text,
            ...($this->truncated ? ['truncated' => true] : []),
            ...($this->quarantine === null ? [] : ['quarantine' => $this->quarantine->flags()]),
        ];
    }

    /**
     * Patří zpráva do místnosti `$roomId`? Přesunutá zpráva patří do své původní i do té, kde je
     * teď, takže návrh z místnosti před přiřazením ji pozná.
     */
    public function isIn(string $roomId): bool
    {
        return $this->roomId === $roomId || $this->originRoomId === $roomId;
    }
}

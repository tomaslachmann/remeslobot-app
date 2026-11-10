<?php

namespace App\Domain\Drawer\Records;

use Carbon\CarbonImmutable;

/**
 * Řádek záznamu z hledání, výpisu nebo podle adresy ({@see RecordKinds::row()}): adresa, podle
 * které jde záznam přečíst celý, to, podle čeho ho člověk pozná, a co záznam dosazuje do věty
 * Báry ({@see Mention}; do {@see toArray()} nepatří, větu skládá kód). Druh, jehož záznam má stav
 * (zakázka), ho řádku dá stálou hodnotou; slovo pro řemeslníka k ní má aplikace.
 */
final readonly class RecordRow
{
    /** Jméno druhu, vždy shodné s druhem v adrese. */
    public string $kind;

    public function __construct(
        public RecordAddress $address,
        public string $title,
        public Mention $mention,
        public ?string $subtitle = null,
        public ?CarbonImmutable $date = null,
        public ?string $status = null,
    ) {
        $this->kind = $address->kind;
    }

    /**
     * Stav nese jen řádek druhu, který ho má, ať výstup pro model zůstane krátký.
     *
     * @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status?: string}
     */
    public function toArray(): array
    {
        return [
            'address' => $this->address->toString(),
            'kind' => $this->kind,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'date' => $this->date?->toIso8601String(),
            ...($this->status === null ? [] : ['status' => $this->status]),
        ];
    }
}

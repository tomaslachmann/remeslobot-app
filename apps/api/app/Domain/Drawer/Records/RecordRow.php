<?php

namespace App\Domain\Drawer\Records;

use Carbon\CarbonImmutable;

/**
 * Řádek záznamu z hledání, výpisu nebo podle adresy ({@see RecordKinds::row()}): adresa, podle
 * které jde záznam přečíst celý, to, podle čeho ho člověk pozná, a co záznam dosazuje do věty
 * Báry ({@see Mention}; do {@see toArray()} nepatří, větu skládá kód).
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
    ) {
        $this->kind = $address->kind;
    }

    /**
     * @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null}
     */
    public function toArray(): array
    {
        return [
            'address' => $this->address->toString(),
            'kind' => $this->kind,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'date' => $this->date?->toIso8601String(),
        ];
    }
}

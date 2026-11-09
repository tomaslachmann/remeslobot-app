<?php

namespace App\Domain\Drawer\Records;

use Carbon\CarbonImmutable;

/**
 * Řádek výsledku hledání nebo výpisu: adresa, podle které jde záznam přečíst celý, a to, podle
 * čeho ho člověk pozná.
 */
final readonly class RecordRow
{
    /** Jméno druhu, vždy shodné s druhem v adrese. */
    public string $kind;

    public function __construct(
        public RecordAddress $address,
        public string $title,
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

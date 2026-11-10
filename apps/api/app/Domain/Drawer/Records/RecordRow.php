<?php

namespace App\Domain\Drawer\Records;

use Carbon\CarbonImmutable;

/**
 * Řádek záznamu z hledání, výpisu nebo podle adresy ({@see RecordKinds::row()}): adresa, podle
 * které jde záznam přečíst celý, a to, podle čeho ho člověk pozná. Druh, jehož záznam má stav
 * (zakázka), ho řádku dá stálou hodnotou; slovo pro řemeslníka k ní má aplikace. Člověk nese
 * iniciálu od modelu (#458) pro avatar v řádku, paměť svůj původ.
 *
 * TODO(#948): `$mention` od #946 nikdo nečte (větu hledání píše Bára celou sama); smazat.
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
        public ?string $initial = null,
        public ?string $origin = null,
    ) {
        $this->kind = $address->kind;
    }

    /**
     * Stav, iniciálu a původ nese jen řádek druhu, který je má, ať výstup pro model zůstane krátký.
     *
     * @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status?: string, initial?: string, origin?: string}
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
            ...($this->initial === null ? [] : ['initial' => $this->initial]),
            ...($this->origin === null ? [] : ['origin' => $this->origin]),
        ];
    }
}

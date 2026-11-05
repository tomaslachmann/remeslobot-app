<?php

namespace App\Domain\Dictation\Corrections;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\AmbiguousCorrection;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Transcript\Transcript;

/**
 * Oprava se dvěma a více sloty, na kterou se parťák po domluvení zeptá (návrh §3.4; rozhodnutí
 * manažera k PR #466): citace řečeného úseku (když rozsah platí), jmenované sloty jako možnosti
 * a u každého hodnota, kterou model ve stejném průchodu navrhl (`null`, když žádnou nebo navrhl
 * smazání, to říká `cleared`). Do bloku se hodnota nedostane (zadrží ji stabilizátor), návrh (#269)
 * ji po odpovědi doplní odsud. Jedna oprava je jeden úsek segmentu: oprava téhož úseku a se společným
 * slotem z pozdějšího průchodu ji nahradí ({@see sameAs()}) a návrh, který nová nemá, po ní zdědí
 * ({@see inheriting()}). Slot, který se změnil nebo už návrh drží, z opravy vypadne ({@see after()}).
 */
final readonly class OpenCorrection
{
    /**
     * @param  non-empty-list<string>  $slots
     * @param  list<array{slot: string, value: array<string, mixed>|null, cleared: bool}>  $options  jmenované sloty s navrženou hodnotou; `cleared` je návrh slot smazat
     */
    public function __construct(
        public array $slots,
        public string $segmentId,
        public int $from,
        public int $to,
        public ?string $quote,
        public array $options,
    ) {}

    /**
     * Otevřená oprava z průchodu. Rozsah, který v přepisu neplatí, nemá citaci (`quote` `null`);
     * otázka se pak zeptá bez ní.
     *
     * @param  list<SlotChange>  $changes  zadržené změny téhož průchodu (navržené hodnoty)
     */
    public static function of(AmbiguousCorrection $correction, Transcript $transcript, array $changes): self
    {
        $quote = $transcript->find($correction->segmentId)?->quote($correction->from, $correction->to);
        $proposed = [];
        foreach ($changes as $change) {
            $proposed[$change->slot] = $change;
        }

        return new self($correction->slots, $correction->segmentId, $correction->from, $correction->to, $quote, array_map(
            fn (string $slot) => ['slot' => $slot, 'value' => ($proposed[$slot] ?? null)?->value?->data, 'cleared' => isset($proposed[$slot]) && $proposed[$slot]->value === null],
            $correction->slots,
        ));
    }

    /** Tatáž oprava z pozdějšího průchodu: slot, u kterého nic nenavrhla, si nechá návrh z `$earlier`. */
    public function inheriting(self $earlier): self
    {
        $known = array_column($earlier->options, null, 'slot');

        return new self($this->slots, $this->segmentId, $this->from, $this->to, $this->quote, array_map(
            fn (array $option) => $option['value'] === null && ! $option['cleared'] ? $known[$option['slot']] ?? $option : $option,
            $this->options,
        ));
    }

    /** Týká se tatáž oprava téhož úseku (stejný segment, překryv rozsahu)? */
    public function covers(string $segmentId, int $from, int $to): bool
    {
        return $this->segmentId === $segmentId && $from < $this->to && $this->from < $to;
    }

    /**
     * Je `$other` tatáž oprava? Překrývá se s ní a mají společný slot (rozsahy z modelu bývají
     * nepřesné, ale opravy různých slotů jsou různé opravy), nebo má stejné sloty a jedna z nich
     * citaci nemá (rozsah mimo segment), takže se úseky porovnat nedají.
     */
    public function sameAs(self $other): bool
    {
        if (array_intersect($this->slots, $other->slots) !== [] && $this->covers($other->segmentId, $other->from, $other->to)) {
            return true;
        }

        return ($this->quote === null || $other->quote === null)
            && array_diff($this->slots, $other->slots) === []
            && array_diff($other->slots, $this->slots) === [];
    }

    /**
     * Oprava po průchodu, který změnil blok z `$before` na `$after`: slot, který se změnil nebo už
     * návrh drží, vypadne. Když z opravy něco vypadlo a zbylým slotům nezůstal návrh, nemá se na co
     * ptát a oprava zaniká (`null`); oprava, ze které nic nevypadlo, zůstane i bez návrhu.
     */
    public function after(Block $before, Block $after): ?self
    {
        $left = array_values(array_filter($this->options, fn (array $option) => ! self::settled($option, $before, $after)));

        if (count($left) === count($this->options)) {
            return $this;
        }

        if ($left === [] || ! array_any($left, fn (array $option) => $option['value'] !== null || $option['cleared'])) {
            return null;
        }

        return new self(array_column($left, 'slot'), $this->segmentId, $this->from, $this->to, $this->quote, $left);
    }

    /**
     * Změnil se slot, nebo už drží návrh? Porovnání bez ohledu na pořadí klíčů: hodnota v bloku může
     * být čerstvě od modelu a návrh i dřívější blok z `jsonb`, které klíče přeskládá.
     *
     * @param  array{slot: string, value: array<string, mixed>|null, cleared: bool}  $option
     */
    private static function settled(array $option, Block $before, Block $after): bool
    {
        $current = $after->slot($option['slot'])->value?->data;

        if ($current != $before->slot($option['slot'])->value?->data) {
            return true;
        }

        return $option['cleared'] ? $current === null : $option['value'] !== null && $option['value'] == $current;
    }

    /** Vyřešila ji platná oprava jednoho ze jmenovaných slotů nad týmž úsekem? */
    public function resolvedBy(SlotCorrection $correction): bool
    {
        return in_array($correction->slot, $this->slots, true) && $this->covers($correction->segmentId, $correction->from, $correction->to);
    }

    /** @return array{slots: non-empty-list<string>, segment_id: string, from: int, to: int, quote: string|null, options: list<array{slot: string, value: array<string, mixed>|null, cleared: bool}>} */
    public function toArray(): array
    {
        return ['slots' => $this->slots, 'segment_id' => $this->segmentId, 'from' => $this->from, 'to' => $this->to, 'quote' => $this->quote, 'options' => $this->options];
    }

    /** @param  array{slots: non-empty-list<string>, segment_id: string, from: int, to: int, quote: string|null, options: list<array{slot: string, value: array<string, mixed>|null, cleared: bool}>}  $data  z {@see toArray()} */
    public static function fromArray(array $data): self
    {
        return new self($data['slots'], $data['segment_id'], $data['from'], $data['to'], $data['quote'], array_map(
            fn (array $option) => ['slot' => $option['slot'], 'value' => $option['value'], 'cleared' => $option['cleared']],
            $data['options'],
        ));
    }
}

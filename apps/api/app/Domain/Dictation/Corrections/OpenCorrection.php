<?php

namespace App\Domain\Dictation\Corrections;

use App\Domain\Crystallization\Delta\AmbiguousCorrection;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Transcript\Transcript;

/**
 * Oprava se dvěma a více sloty, na kterou se parťák po domluvení zeptá (návrh §3.4; rozhodnutí
 * manažera k PR #466): citace řečeného úseku (když rozsah platí), jmenované sloty jako možnosti
 * a u každého hodnota, kterou model ve stejném průchodu navrhl (`null`, když žádnou). Do bloku se
 * hodnota nedostane ({@see CorrectionHold}), návrh (#269) ji po odpovědi doplní odsud. Jedna oprava
 * je jeden úsek segmentu: oprava téhož úseku z pozdějšího průchodu ji nahradí ({@see sameAs()}).
 */
final readonly class OpenCorrection
{
    /**
     * @param  non-empty-list<string>  $slots
     * @param  list<array{slot: string, value: array<string, mixed>|null}>  $options  jmenované sloty s navrženou hodnotou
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
     * @param  list<SlotChange>  $changes  změny téhož průchodu (navržené hodnoty)
     */
    public static function of(AmbiguousCorrection $correction, Transcript $transcript, array $changes): self
    {
        $quote = $transcript->find($correction->segmentId)?->quote($correction->from, $correction->to);
        $proposed = [];
        foreach ($changes as $change) {
            $proposed[$change->slot] = $change->value?->data;
        }

        return new self($correction->slots, $correction->segmentId, $correction->from, $correction->to, $quote, array_map(
            fn (string $slot) => ['slot' => $slot, 'value' => $proposed[$slot] ?? null],
            $correction->slots,
        ));
    }

    /** Týká se tatáž oprava téhož úseku (stejný segment, překryv rozsahu)? */
    public function covers(string $segmentId, int $from, int $to): bool
    {
        return $this->segmentId === $segmentId && $from < $this->to && $this->from < $to;
    }

    /**
     * Je `$other` tatáž oprava? Stejný úsek, nebo stejné sloty, když jedna z nich citaci nemá
     * (rozsah mimo segment), takže se úseky porovnat nedají.
     */
    public function sameAs(self $other): bool
    {
        if ($this->covers($other->segmentId, $other->from, $other->to)) {
            return true;
        }

        return ($this->quote === null || $other->quote === null)
            && array_diff($this->slots, $other->slots) === []
            && array_diff($other->slots, $this->slots) === [];
    }

    /** Vyřešila ji platná oprava jednoho ze jmenovaných slotů nad týmž úsekem? */
    public function resolvedBy(SlotCorrection $correction): bool
    {
        return in_array($correction->slot, $this->slots, true) && $this->covers($correction->segmentId, $correction->from, $correction->to);
    }

    /** @return array{slots: non-empty-list<string>, segment_id: string, from: int, to: int, quote: string|null, options: list<array{slot: string, value: array<string, mixed>|null}>} */
    public function toArray(): array
    {
        return ['slots' => $this->slots, 'segment_id' => $this->segmentId, 'from' => $this->from, 'to' => $this->to, 'quote' => $this->quote, 'options' => $this->options];
    }

    /** @param  array{slots: non-empty-list<string>, segment_id: string, from: int, to: int, quote: string|null, options: list<array{slot: string, value: array<string, mixed>|null}>}  $data  z {@see toArray()} */
    public static function fromArray(array $data): self
    {
        return new self($data['slots'], $data['segment_id'], $data['from'], $data['to'], $data['quote'], array_map(
            fn (array $option) => ['slot' => $option['slot'], 'value' => $option['value']],
            $data['options'],
        ));
    }
}

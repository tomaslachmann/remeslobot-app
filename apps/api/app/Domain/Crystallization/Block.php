<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use InvalidArgumentException;

/**
 * Stav slotů bloku, který při diktátu vzniká živě (`CONTEXT.md`), jeho řádky a druh věty.
 * Blok drží i sloty druhu, který model vrátil dřív; co z nich platí, určí druh věty.
 * Neměnný; slot, který blok nezná, je prázdný. Řádky mají stabilní `row_id`, který přiděluje
 * kód a model ho od dalšího okna jen vrací (ADR 0042, M2); řádek se nikdy neodebere. Blok bez
 * druhu věty ještě neprošel prvním oknem: model dostane schéma `Router`.
 */
final readonly class Block
{
    /** Klíče bloku jako dat ({@see toArray()}). */
    private const string KIND = 'sentence_kind';

    private const string ROWS = 'rows';

    private const string SLOTS = 'slots';

    /** @var array<string, Slot> */
    private array $slots;

    /**
     * @param  list<Slot>  $slots
     * @param  list<string>  $rows  `row_id` řádků v pořadí, v jakém vznikly
     * @param  string|null  $sentenceKind  druh věty, jehož schéma model vyplní v dalším okně
     */
    public function __construct(array $slots = [], private array $rows = [], public ?string $sentenceKind = null)
    {
        $indexed = [];

        foreach ($slots as $slot) {
            $indexed[$slot->key] = $slot;
        }

        $this->slots = $indexed;
    }

    public function slot(string $key): Slot
    {
        return $this->slots[$key] ?? Slot::empty($key);
    }

    /** @return list<Slot> */
    public function slots(): array
    {
        return array_values($this->slots);
    }

    public function with(Slot $slot): self
    {
        return new self(array_values([...$this->slots, $slot->key => $slot]), $this->rows, $this->sentenceKind);
    }

    /** Řemeslník ťukl na slot: kód ho od teď nezmění. */
    public function lock(string $key): self
    {
        return $this->with($this->slot($key)->locked());
    }

    /** @return list<string> `row_id` řádků v pořadí, v jakém vznikly */
    public function rows(): array
    {
        return $this->rows;
    }

    /** `row_id`, který dostane příští nový řádek; řádky se neodebírají, takže se neopakuje. */
    public function nextRowId(): string
    {
        return 'r'.(count($this->rows) + 1);
    }

    public function withRow(string $rowId): self
    {
        if (in_array($rowId, $this->rows, true)) {
            throw new InvalidArgumentException("Řádek {$rowId} v bloku už je.");
        }

        return new self($this->slots(), [...$this->rows, $rowId], $this->sentenceKind);
    }

    /**
     * Blok pro druh věty, který model v okně vrátil. Jiný druh než dosud přepne schéma od
     * dalšího okna (návrh §3.2). Sloty i jejich stav zůstanou všechny, i ty, které nový druh
     * nemá, a zamčené: co je z bloku vidět v okně a v návrhu, určí druh. Návrat k předchozímu
     * druhu tak vrátí i jeho hodnoty a zámky.
     */
    public function withSentenceKind(string $sentenceKind): self
    {
        return $this->sentenceKind === $sentenceKind ? $this : new self($this->slots(), $this->rows, $sentenceKind);
    }

    /** Patří slot bloku? Slot mimo řádky ano, slot v řádku jen tehdy, když blok řádek zná. */
    public function canHold(string $key): bool
    {
        $rowId = RowSlot::rowId($key);

        return $rowId === null || in_array($rowId, $this->rows, true);
    }

    /**
     * Hodnoty slotů mimo řádky (`SlotValue::$data`), prázdný slot je `null`.
     *
     * @param  list<string>  $fields
     * @return array<string, array<string, mixed>|null>
     */
    public function values(array $fields): array
    {
        return array_combine($fields, array_map(fn (string $field) => $this->slot($field)->value?->data, $fields));
    }

    /**
     * Hodnoty polí každého řádku, který má aspoň jedno pole vyplněné, v pořadí, v jakém řádky
     * vznikly, s jejich `row_id`. Řádek bez hodnot (všechna pole smazaná) se vynechá.
     *
     * @param  list<string>  $fields
     * @return list<array<string, mixed>>
     */
    public function rowValues(array $fields): array
    {
        $rows = [];

        foreach ($this->rows as $rowId) {
            $values = array_combine($fields, array_map(fn (string $field) => $this->slot(RowSlot::key($rowId, $field))->value?->data, $fields));

            if (array_filter($values, fn (?array $value) => $value !== null) !== []) {
                $rows[] = ['row_id' => $rowId, ...$values];
            }
        }

        return $rows;
    }

    /**
     * Sloty druhu věty `$of`: co z bloku platí v okně a v návrhu. Blok drží i sloty dřívějšího
     * druhu, ty sem nepatří.
     *
     * @return list<Slot>
     */
    public function slotsOf(SentenceSlots $of): array
    {
        return array_values(array_filter($this->slots, fn (Slot $slot) => $of->holds($slot->key)));
    }

    /**
     * Blok jako data pro uložení mezi okny diktátu: druh věty, řádky a všechny sloty, i ty
     * dřívějšího druhu (návrat k druhu je vrátí).
     *
     * @return array{sentence_kind: string|null, rows: list<string>, slots: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        $kind = $this->sentenceKind;

        return [self::KIND => $kind, self::ROWS => $this->rows, self::SLOTS => array_map(fn (Slot $slot) => $slot->toArray(), $this->slots())];
    }

    /**
     * Blok uložený {@see toArray()}.
     *
     * @param  array{sentence_kind: string|null, rows: list<string>, slots: list<array<string, mixed>>}  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var list<array{slot: string, state: string, value: array<string, mixed>|null, question: array{slot: string, question: string, options: list<array<string, mixed>>}|null, previous_value: array<string, mixed>|null, frozen_after: string|null}> $slots */
        $slots = $data[self::SLOTS];

        return new self(array_map(Slot::fromArray(...), $slots), $data[self::ROWS], $data[self::KIND]);
    }

    /**
     * Otázky nejasných slotů druhu věty `$of`, jedna na slot; po domluvení se z nich stanou
     * otázky řemeslníkovi. Blok drží i sloty dřívějšího druhu, jejich otázky sem nepatří.
     *
     * @return list<SlotQuestion>
     */
    public function questions(SentenceSlots $of): array
    {
        $questions = [];

        foreach ($this->slots as $slot) {
            if ($slot->state === SlotState::Unclear && $slot->question !== null && $of->holds($slot->key)) {
                $questions[] = $slot->question;
            }
        }

        return $questions;
    }
}

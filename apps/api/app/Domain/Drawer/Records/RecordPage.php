<?php

namespace App\Domain\Drawer\Records;

/**
 * Stránka výpisu záznamů: řádky, počet všech záznamů, které dotazu odpovídají (ne jen na
 * stránce), a kurzor další stránky (`null` = poslední stránka). `hidden` je fakt pro Báru: kolik záznamů dotazu
 * se jí nenabídlo ({@see OfferedRecords}, #297); aplikace řemeslníka má vždy nulu a v {@see toArray()} není.
 */
final readonly class RecordPage
{
    /**
     * @param  list<RecordRow>  $items
     */
    public function __construct(public array $items, public int $count, public ?string $nextCursor = null, public int $hidden = 0) {}

    /** Táž stránka s počtem záznamů, které se čtoucímu nenabídly. */
    public function keeping(int $hidden): self
    {
        return new self($this->items, $this->count, $this->nextCursor, max(0, $hidden));
    }

    /**
     * Adresy záznamů na stránce, v jejím pořadí.
     *
     * @return list<RecordAddress>
     */
    public function addresses(): array
    {
        return array_map(fn (RecordRow $row): RecordAddress => $row->address, $this->items);
    }

    /**
     * @return array{items: list<array<string, mixed>>, count: int, next_cursor: string|null}
     */
    public function toArray(): array
    {
        return [
            'items' => array_map(fn (RecordRow $row) => $row->toArray(), $this->items),
            'count' => $this->count,
            'next_cursor' => $this->nextCursor,
        ];
    }
}

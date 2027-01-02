<?php

namespace App\Domain\Quotes\Discount\Targets\Item;

use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\Targets\DiscountTarget;
use Illuminate\Support\Str;

/**
 * Sleva na jednu položku: řádek slevy je hned pod ní. Položku drží jejím klíčem řádku ({@see QuoteLine::$key}), ne
 * názvem: přejmenování, jiná cena ani jiné místo v nabídce slevu nezmění a název řádku slevy se bere z položky při
 * každém zápisu. Když položka s tím klíčem v nabídce není, sleva s ní zmizela.
 */
final readonly class QuoteItem implements DiscountTarget
{
    public function __construct(private int $key) {}

    public static function key(): string
    {
        return 'item';
    }

    public static function from(array $stored): ?self
    {
        $key = $stored['item'] ?? null;

        return is_int($key) ? new self($key) : null;
    }

    public function data(): array
    {
        return ['item' => $this->key];
    }

    public function itemKey(): int
    {
        return $this->key;
    }

    public function scope(array $items): array
    {
        return array_keys(array_filter($items, fn (QuoteLine $item): bool => $item->key === $this->key));
    }

    public function title(string $discount, array $items): string
    {
        return Str::limit("{$discount} – {$this->name($items)}", QuoteLine::NAME_LIMIT - 1, '…');
    }

    public function spoken(array $items): string
    {
        return " na položku „{$this->name($items)}“";
    }

    /** @param  list<QuoteLine>  $items */
    private function name(array $items): string
    {
        return array_find($items, fn (QuoteLine $item): bool => $item->key === $this->key)->name ?? '';
    }
}

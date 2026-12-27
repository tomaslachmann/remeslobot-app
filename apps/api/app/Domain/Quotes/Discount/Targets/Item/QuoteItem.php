<?php

namespace App\Domain\Quotes\Discount\Targets\Item;

use App\Domain\Actions\Rejection;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\Targets\DiscountTarget;
use Illuminate\Support\Str;

/**
 * Sleva na jednu položku: řádek slevy je hned pod ní. Položka nemá stálý klíč (úprava větou posílá celý seznam), proto
 * ji sleva drží názvem, přesně jak je v nabídce: když položka s tím názvem v nabídce není, sleva s ní zmizela, a když
 * je jich víc, nejde poznat, ke které patří. Název je tu identifikátor, nikdo ho nečte jako češtinu (ADR 0041).
 */
final readonly class QuoteItem implements DiscountTarget
{
    public function __construct(private string $name) {}

    public static function key(): string
    {
        return 'item';
    }

    public static function from(array $stored): ?self
    {
        $name = $stored['item'] ?? null;

        return is_string($name) && $name !== '' ? new self($name) : null;
    }

    public function data(): array
    {
        return ['item' => $this->name];
    }

    public function scope(array $items): array
    {
        $named = array_keys(array_filter($items, fn (QuoteLine $item): bool => $item->name === $this->name));
        if (count($named) > 1) {
            throw new Rejection(self::AMBIGUOUS, "V nabídce je víc položek s názvem „{$this->name}“, takže nejde poznat, ke které sleva patří.");
        }

        return $named;
    }

    public function title(string $discount): string
    {
        return Str::limit("{$discount} – {$this->name}", QuoteLine::NAME_LIMIT - 1, '…');
    }

    public function spoken(): string
    {
        return " na položku „{$this->name}“";
    }

    public function following(array $before, array $after): self
    {
        $index = array_search($this->name, $before, true);

        return $index === false || ! isset($after[$index]) ? $this : new self($after[$index]);
    }
}

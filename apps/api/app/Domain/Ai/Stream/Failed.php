<?php

namespace App\Domain\Ai\Stream;

/**
 * Volání selhalo (poskytovatel, síť, nebo se v tahu nepovedl záznam volání). Co už přišlo,
 * neplatí. Nese jen kategorii a obecnou zprávu; detail od poskytovatele je v `model_calls.error`.
 */
final readonly class Failed implements Event
{
    public function __construct(public FailureCategory $category) {}

    public function payload(): array
    {
        return ['type' => 'error', 'category' => $this->category->value, 'message' => $this->category->message()];
    }
}

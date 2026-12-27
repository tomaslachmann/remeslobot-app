<?php

namespace App\Domain\Quotes\Discount\Targets;

use App\Domain\Quotes\Discount\Targets\Item\QuoteItem;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;

/** Cíle slevy z nabídky: jediný seznam a jediné čtení cíle z uložené slevy. Nový cíl = nový modul a řádek tady. */
final class Targets
{
    /** @var list<class-string<DiscountTarget>> */
    private const array KINDS = [WholeQuote::class, QuoteItem::class];

    /**
     * Cíl uložené slevy; `null`, když ho nejde přečíst.
     *
     * @param  array<string, mixed>  $stored
     */
    public static function of(array $stored): ?DiscountTarget
    {
        $kind = array_find(self::KINDS, fn (string $kind): bool => $kind::key() === ($stored['target'] ?? null));

        return $kind === null ? null : $kind::from($stored);
    }

    /** @return array<string, int|string> cíl k uložení */
    public static function data(DiscountTarget $target): array
    {
        return ['target' => $target::key(), ...$target->data()];
    }
}

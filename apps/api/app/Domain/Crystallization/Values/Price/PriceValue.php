<?php

namespace App\Domain\Crystallization\Values\Price;

use App\Domain\Crystallization\Values\StructuredValue;

/**
 * Řečená cena v haléřích a její vztah k řádku. Vztah určuje jen tohle pole, nikdy předložky
 * v textu; `unclear` je otázka (návrh §3.4).
 */
final readonly class PriceValue extends StructuredValue
{
    public const string NAME = 'price';

    /** Cena za jednotku (jediná, která smí do ceníku). */
    public const string PER_UNIT = 'per_unit';

    /** Cena za celý řádek bez ohledu na množství. */
    public const string PER_LINE = 'per_line';

    /** Vztah ceny k řádku: za jednotku, za celý řádek, nejasné. */
    public const array RELATIONS = [self::PER_UNIT, self::PER_LINE, 'unclear'];

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return [
            'amount' => ['type' => 'integer', 'description' => 'částka v haléřích'],
            'relation' => ['type' => 'string', 'enum' => self::RELATIONS],
        ];
    }
}

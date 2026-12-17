<?php

namespace App\Domain\Crystallization\Values\Price;

use App\Domain\Crystallization\Values\ModelValueUnits;
use App\Domain\Crystallization\Values\StructuredValue;
use App\Domain\Units\Money\MoneyInput;

/**
 * Řečená cena a její vztah k řádku. Vztah určuje jen tohle pole, nikdy předložky v textu; `unclear` je otázka
 * (návrh §3.4). Blok, mobil a výpočty drží částku v haléřích (celé číslo); model ji čte a vrací jako číslo v korunách
 * podle {@see MoneyInput} (#2059), převod je jen na hranici s modelem ({@see ModelValueUnits}).
 */
final readonly class PriceValue extends StructuredValue implements ModelValueUnits
{
    public const string NAME = 'price';

    /** Cena za jednotku (jediná, která smí do ceníku). */
    public const string PER_UNIT = 'per_unit';

    /** Cena za celý řádek bez ohledu na množství. */
    public const string PER_LINE = 'per_line';

    /** Vztah ceny k řádku: za jednotku, za celý řádek, nejasné. */
    public const array RELATIONS = [self::PER_UNIT, self::PER_LINE, 'unclear'];

    /** Pole s částkou. */
    private const string AMOUNT = 'amount';

    /**
     * Je cena `$price` (`SlotValue::$data`) cena ceníku `$listUnitPrice`? Jen cena za jednotku v téže výši; cena za
     * celý řádek se s cenou ceníku za jednotku neporovnává. Jediné místo toho pravidla: podle něj se u položky ceníku
     * ptá krystalizace (`ItemSentence`) a náhled faktury bere řečenou cenu (`Totals`, #1162).
     *
     * @param  array<string, mixed>|null  $price
     */
    public static function isListPrice(?array $price, int $listUnitPrice): bool
    {
        return ($price['relation'] ?? null) === self::PER_UNIT && ($price[self::AMOUNT] ?? null) === $listUnitPrice;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return [
            self::AMOUNT => MoneyInput::schema('Řečená cena.'),
            'relation' => ['type' => 'string', 'enum' => self::RELATIONS],
        ];
    }

    /** Částka v bloku je celé číslo v haléřích; schéma pustí i desetinné číslo, protože model posílá koruny. */
    public function valid(array $data): bool
    {
        return parent::valid($data) && is_int($data[self::AMOUNT] ?? null);
    }

    /** Koruny od modelu na haléře; co převést nejde (záporné, víc desetinných míst), je `null` a {@see valid()} ho neuzná. */
    public function fromModel(array $data): array
    {
        return array_replace($data, [self::AMOUNT => MoneyInput::minorUnits($data[self::AMOUNT] ?? null)]);
    }

    public function forModel(array $data): array
    {
        $amount = $data[self::AMOUNT] ?? null;

        return is_int($amount) ? array_replace($data, [self::AMOUNT => MoneyInput::number($amount)]) : $data;
    }
}

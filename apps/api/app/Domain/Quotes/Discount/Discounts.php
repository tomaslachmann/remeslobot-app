<?php

namespace App\Domain\Quotes\Discount;

use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;

/**
 * Druhy slevy z nabídky: jediný seznam a jediné čtení slevy z uložených polí (volba na kartě, vstup příkazu, žádost
 * zákazníka). Nový druh = nový modul v `Kinds` a řádek tady.
 */
final class Discounts
{
    /** Předpona polí se slevou, kterou zákazník chce. */
    public const string REQUESTED = 'requested_';

    /** „Bez slevy“ v uložené volbě na kartě: sleva to není, {@see self::of()} pro ni vrátí `null`. */
    public const array NONE = ['discount_bp' => 0];

    /** @var list<class-string<Discount>> */
    private const array KINDS = [PercentDiscount::class, AmountDiscount::class];

    /** @return list<string> pole všech druhů */
    public static function fields(string $prefix = ''): array
    {
        return array_map(fn (string $kind): string => $prefix.$kind::field(), self::KINDS);
    }

    /**
     * Sleva z polí `$data`, ve kterých je vyplněné právě jedno; `null`, když není nebo je mimo meze svého druhu.
     *
     * @param  array<string, mixed>  $data
     */
    public static function of(array $data, string $prefix = ''): ?Discount
    {
        $given = array_filter(self::KINDS, fn (string $kind): bool => isset($data[$prefix.$kind::field()]));
        $kind = count($given) === 1 ? reset($given) : null;
        $value = $kind === null ? null : $data[$prefix.$kind::field()];

        return $kind !== null && is_int($value) ? $kind::from($value) : null;
    }

    /**
     * Sleva jako pole k uložení; bez slevy nic.
     *
     * @return ($prefix is '' ? array{discount_bp?: int, discount_amount?: int} : array<string, int>)
     */
    public static function data(?Discount $discount, string $prefix = ''): array
    {
        return $discount === null ? [] : [$prefix.$discount::field() => $discount->value()];
    }
}

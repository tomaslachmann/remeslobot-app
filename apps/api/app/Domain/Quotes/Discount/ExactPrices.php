<?php

namespace App\Domain\Quotes\Discount;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\ExactAmount;

/**
 * Rozdělení haléřů, o které slevu míjí zaokrouhlení cen za jednotku, mezi položky (#2444). Množství 29 a 16 zvlášť umí jen
 * násobky 29 a 16 haléřů, dohromady ale každý součet, proto se nehledá jedna položka, ale kombinace přes všechny.
 *
 * Jde se od položky, kterou haléř ceny pohne nejvíc, k té nejjemnější: u každé se zkusí ceny kolem té, která by zbylý
 * rozdíl dohnala sama, a z rozdělaných kombinací zůstane {@see self::KEPT} těch, které částky položek posunou nejméně. Kroků je
 * proto nejvýš počet položek × KEPT × (2 × AROUND + 1) a výsledek je pro tytéž položky vždy stejný. Součty dokladu tady nikdo
 * nepočítá: váha položky je odhad a kandidáty ověří {@see DiscountedTotals} skutečným výpočtem.
 */
final class ExactPrices
{
    /** Kolik haléřů kolem ceny, která rozdíl dožene, se zkouší: polovina množství 40 stačí i pro sousední množství. */
    private const int AROUND = 20;

    private const int KEPT = 200;

    /** Kolik kandidátů se vrátí k ověření. */
    private const int CANDIDATES = 30;

    /** Jednotka váhy položky: o kolik se pohne cena nabídky, když se částka položky pohne o tolik haléřů. */
    public const int WEIGHT_UNIT = 1_000_000;

    /**
     * Ceny za jednotku (v pořadí `$lines`), se kterými cena nabídky vyjde podle odhadu nejblíž, nejlepší první.
     *
     * @param  list<array{price: int, max: int, thousandths: int, weight: int}>  $lines  cena po slevě, cena před slevou, množství v tisícinách a váha
     * @param  int  $missing  o kolik haléřů má být cena nabídky vyšší
     * @return list<list<int>>
     *
     * @throws Rejection když je částka mimo rozsah
     */
    public static function candidates(array $lines, int $missing): array
    {
        // Položka zdarma nebo se záporným množstvím haléře nenese.
        $order = array_keys(array_filter($lines, fn (array $line): bool => $line['max'] > 0 && $line['thousandths'] > 0 && $line['weight'] > 0));
        usort($order, fn (int $a, int $b): int => $lines[$b]['thousandths'] * $lines[$b]['weight'] <=> $lines[$a]['thousandths'] * $lines[$a]['weight']);
        $kept = [['left' => $missing * self::WEIGHT_UNIT, 'moved' => 0, 'prices' => array_column($lines, 'price')]];
        foreach ($order as $step => $index) {
            /** @var array<int, array{left: int, moved: int, prices: array<int, int>}> $found */
            $found = [];
            $moves = [];
            foreach ($kept as $state) {
                foreach (self::around($lines[$index], $state['left']) as $price) {
                    $moved = $moves[$price] ??= self::moved($lines[$index], $price);
                    $left = $state['left'] - $moved * $lines[$index]['weight'];
                    $cost = $state['moved'] + abs($moved);
                    if (! isset($found[$left]) || $cost < $found[$left]['moved']) {
                        $found[$left] = ['left' => $left, 'moved' => $cost, 'prices' => array_replace($state['prices'], [$index => $price])];
                    }
                }
            }
            $last = $step === array_key_last($order);
            usort($found, fn (array $a, array $b): int => self::rank($a, $last) <=> self::rank($b, $last));
            $kept = array_slice($found, 0, $last ? self::CANDIDATES : self::KEPT);
        }

        return array_map(fn (array $state): array => array_values($state['prices']), $kept);
    }

    /**
     * Ceny položky, které stojí za zkoušku: kolem té, která rozdíl `$left` dožene, vždy mezi 0 a cenou před slevou.
     *
     * @param  array{price: int, max: int, thousandths: int, weight: int}  $line
     * @return list<int>
     *
     * @throws Rejection
     */
    private static function around(array $line, int $left): array
    {
        $ideal = min($line['max'], max(0, $line['price'] + ExactAmount::mulDiv($left, 1000, $line['thousandths'] * $line['weight'])));

        return range(max(0, $ideal - self::AROUND), min($line['max'], $ideal + self::AROUND));
    }

    /**
     * O kolik haléřů se pohne částka položky s cenou `$price`.
     *
     * @param  array{price: int, max: int, thousandths: int, weight: int}  $line
     *
     * @throws Rejection
     */
    private static function moved(array $line, int $price): int
    {
        return ExactAmount::mulDiv($price, $line['thousandths'], 1000) - ExactAmount::mulDiv($line['price'], $line['thousandths'], 1000);
    }

    /**
     * Pořadí kombinace, menší je lepší. Dokud zbývají jemnější položky, je zbylý rozdíl jen další posun; u poslední
     * rozhoduje, kolik haléřů chybí.
     *
     * @param  array{left: int, moved: int, prices: array<int, int>}  $state
     * @return array{int, int, int}
     */
    private static function rank(array $state, bool $last): array
    {
        $missing = intdiv(abs($state['left']), self::WEIGHT_UNIT);

        return [$last ? $missing : $state['moved'] + $missing, $state['moved'], $state['left']];
    }
}

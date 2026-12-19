<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\Measure;
use App\Domain\Jobs\Finances\JobWorkBalance;

/**
 * „Zbývá na práci“ u zakázky pro aplikaci (#1547): částky v haléřích CZK z jediné definice {@see JobWorkBalance}, nic
 * se tu nepočítá znovu. Model dostává tutéž věc ve tvaru k vyslovení ({@see JobWorkBalance::spoken()}), haléře ne.
 */
final class DrawerJobWorkBalance
{
    /**
     * @return array{basis: string, currency: string, invoiced_hellers: int, costs_hellers: int, remaining_hellers: int, nothing_invoiced: bool, complete: bool, gaps: list<array{kind: string, count: int}>, other_currencies: list<array{currency: string, costs_hellers: int, count: int}>}
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public static function of(JobWorkBalance $balance): array
    {
        return [
            'basis' => $balance->basis,
            'currency' => Measure::CZK,
            'invoiced_hellers' => $balance->invoiced,
            'costs_hellers' => $balance->costs,
            'remaining_hellers' => $balance->remaining(),
            'nothing_invoiced' => $balance->nothingInvoiced(),
            'complete' => $balance->complete(),
            'gaps' => array_map(fn (string $kind, int $count): array => ['kind' => $kind, 'count' => $count], array_keys($balance->gaps), $balance->gaps),
            'other_currencies' => array_map(fn (string $currency, array $other): array => ['currency' => $currency, 'costs_hellers' => $other['sum'], 'count' => $other['count']], array_keys($balance->otherCurrencies), $balance->otherCurrencies),
        ];
    }
}

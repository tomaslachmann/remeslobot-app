<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Records\Measure;
use App\Domain\Drawer\Records\Quotes\QuotesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Jobs\Finances\JobMoney;

/** Peníze zakázky do hlavičky detailu pro aplikaci (#293): haléře CZK z {@see JobMoney}, nic se tu nepočítá znovu. */
final class DrawerJobMoney
{
    /** @return array{currency: string, quote: array{address: string, payable_hellers: int|null, state: string}|null, paid_hellers: int} */
    public static function of(JobMoney $money): array
    {
        $payable = $money->quote['revision']->totals['payable'] ?? null;

        return [
            'currency' => Measure::CZK,
            'quote' => $money->quote === null ? null : [
                'address' => (new RecordAddress(QuotesRecordKind::NAME, $money->quote['revision']->quote_id))->toString(),
                'payable_hellers' => is_int($payable) ? $payable : null,
                'state' => $money->quote['state'],
            ],
            'paid_hellers' => $money->paid,
        ];
    }
}

<?php

namespace App\Domain\Drawer\Records\Jobs;

use App\Domain\Drawer\Records\Measure;
use App\Domain\Drawer\Records\Quotes\QuotesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Jobs\Finances\JobMoney;

/**
 * Peníze zakázky, jak je dostane aplikace v detailu zakázky (#293), ve výpisu zakázek a v kapitolách člověka (#1526):
 * haléře CZK z {@see JobMoney}, nic se tu nepočítá znovu.
 */
final class ShownJobMoney
{
    /** @return array{currency: string, quote: array{address: string, payable_hellers: int|null, state: string}|null, paid_hellers: int} */
    public static function of(JobMoney $money): array
    {
        return [
            'currency' => Measure::CZK,
            'quote' => $money->quote === null ? null : [
                'address' => (new RecordAddress(QuotesRecordKind::NAME, $money->quote->quoteId))->toString(),
                'payable_hellers' => $money->quote->payable,
                'state' => $money->quote->state,
            ],
            'paid_hellers' => $money->paid,
        ];
    }
}

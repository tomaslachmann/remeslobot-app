<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Records\Measure;
use App\Domain\Drawer\Records\Quotes\QuotesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Jobs\Finances\JobMoney;

/**
 * Peníze zakázky pro aplikaci v detailu zakázky (#293), ve výpisu zakázek a v kapitolách člověka (#1526): haléře CZK
 * z {@see JobMoney::toArray()}, nic se tu nepočítá znovu.
 */
final class DrawerJobMoney
{
    /**
     * @param  array{quote: array{id: string, payable: int|null, state: string}|null, paid: int}  $money
     * @return array{currency: string, quote: array{address: string, payable_hellers: int|null, state: string}|null, paid_hellers: int}
     */
    public static function of(array $money): array
    {
        return [
            'currency' => Measure::CZK,
            'quote' => $money['quote'] === null ? null : [
                'address' => (new RecordAddress(QuotesRecordKind::NAME, $money['quote']['id']))->toString(),
                'payable_hellers' => $money['quote']['payable'],
                'state' => $money['quote']['state'],
            ],
            'paid_hellers' => $money['paid'],
        ];
    }
}

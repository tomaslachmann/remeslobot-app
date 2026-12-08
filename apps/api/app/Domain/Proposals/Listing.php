<?php

namespace App\Domain\Proposals;

use App\Domain\Proposals\Internal\VisibleProposals;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Které návrhy výpis {@see Proposals::waiting()} bere (#1822): čekající věci (kontext tahu, počty), čekající věci i čerstvá
 * oznámení (výpis pro aplikaci, push, soudce evalů), nebo jen čerstvá oznámení (kontext Báry). Oznámení nečeká na rozhodnutí, ale Bára o něm ví (ADR 0049 zásada 10): je vidět, dokud je
 * čerstvé ({@see self::NOTICE_DAYS} dní).
 */
enum Listing
{
    /** Jak dlouho je oznámení vidět v aplikaci a v kontextu Báry; pak zestárne samo, nepotvrzuje se (#1822). */
    public const int NOTICE_DAYS = 7;

    /** Dokud je předchozí oznámení „zákazník se vrátil“ tak nové, další pro téhož zákazníka nevznikne (#1822). */
    public const int CUSTOMER_BACK_HOURS = 24;

    case Waiting;
    case Everything;
    case Information;

    /** Od kdy je oznámení čerstvé. */
    public static function freshSince(): CarbonImmutable
    {
        return now()->toImmutable()->subDays(self::NOTICE_DAYS);
    }

    /** Od kdy je oznámení „zákazník se vrátil“ dost nové, aby další nevzniklo. */
    public static function customerBackSince(): CarbonImmutable
    {
        return now()->toImmutable()->subHours(self::CUSTOMER_BACK_HOURS);
    }

    /** @return Builder<Proposal> */
    public function query(VisibleProposals $visible): Builder
    {
        return match ($this) {
            self::Waiting => $visible->open(),
            self::Everything => $visible->pending(),
            self::Information => $visible->informing(),
        };
    }
}

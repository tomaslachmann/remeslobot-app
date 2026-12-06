<?php

namespace App\Domain\Proposals;

use App\Domain\Proposals\Internal\VisibleProposals;
use Illuminate\Database\Eloquent\Builder;

/**
 * Které otevřené návrhy výpis {@see Proposals::waiting()} bere (#1822): čekající věci (kontext tahu, počty), všechno
 * včetně oznámení, která jen informují (výpis pro aplikaci, push, soudce evalů), nebo jen taková oznámení (nepřečtená
 * oznámení v kontextu Báry). Oznámení nečeká na rozhodnutí, ale Bára o něm ví (ADR 0049 zásada 10).
 */
enum Listing
{
    case Waiting;
    case Everything;
    case Information;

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

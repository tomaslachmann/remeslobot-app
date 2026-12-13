<?php

namespace App\Domain\Quotes\JobStatus;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\StatusFollowers\JobStatusFollower;
use App\Domain\Quotes\Events\QuoteDeclined;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use LogicException;

/**
 * Ztracená zakázka převede čekající nabídky na odmítnuté (#1534, story #47 UC-6): zákazník je v portálu už nepřijme.
 * Čekající je jen odeslaná nabídka (`sent`, i po platnosti); koncept zákazník neviděl a přijatá, odmítnutá ani stažená
 * na odpověď nečekají, ty zůstanou. Odmítnutí nese verzi, kterou zákazník viděl, bez důvodu (důvod je text zákazníka)
 * a aktérem je ten, kdo zakázku uzavřel. Znovuotevření zakázky nabídky nevrací: řemeslník může poslat novou verzi.
 */
final class DeclineQuotesOfLostJob implements JobStatusFollower
{
    public function follow(ActionContext $context, Job $job): void
    {
        if ($job->status !== JobStatus::Lost) {
            return;
        }
        /** @var list<string> $pending */
        $pending = Quote::query()->where('job_id', $job->id)->where('state', Quote::SENT)->orderBy('id')->pluck('id')->all();
        foreach ($pending as $quoteId) {
            $quote = LockedAggregate::find(Quote::class, $quoteId);
            if ($quote->state !== Quote::SENT) {
                continue;
            }
            $seen = SentQuotes::latest($quote->id) ?? throw new LogicException("Odeslaná nabídka {$quote->id} nemá odeslanou verzi.");
            $quote->state = Quote::DECLINED;
            $quote->decline_reason = null;
            $quote->recordChange($context, $seen, QuoteDeclined::class);
        }
    }
}

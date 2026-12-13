<?php

namespace App\Domain\Quotes\JobStatus;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\StatusFollowers\JobStatusFollower;
use App\Domain\Quotes\Events\QuoteDeclined;
use App\Domain\Quotes\Messages\QueuedLinks\QueuedQuoteLinks;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use LogicException;

/**
 * Ztracená zakázka převede čekající nabídky na odmítnuté (#1534, story #47 UC-6): zákazník je v portálu už nepřijme.
 * Čekající je jen odeslaná nabídka (`sent`, i po platnosti); koncept zákazník neviděl a přijatá, odmítnutá ani stažená
 * na odpověď nečekají, ty zůstanou. Odmítnutí nese verzi, kterou zákazník viděl, bez důvodu (důvod je text zákazníka; odeslaná nabídka žádný nemá, `SendQuote` ho maže)
 * a aktérem je ten, kdo zakázku uzavřel. Zařazený odkaz na nabídku, který ještě neodešel, stáhne. Znovuotevření zakázky
 * nabídky nevrací: řemeslník může poslat novou verzi.
 *
 * TODO(#1533): podnět z `quote.declined` musí číst aktéra (zákazník přes odkaz, nebo ten, kdo zakázku uzavřel), jinak
 * Bára řekne, že nabídku odmítl zákazník.
 */
final class DeclineQuotesOfLostJob implements JobStatusFollower
{
    /** Důvod stažení zařazené zprávy s odkazem na nabídku ztracené zakázky ({@see QueuedQuoteLinks}). */
    public const string MESSAGE_WITHDRAWN = 'quote_job_lost';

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
            $quote->recordChange($context, $seen, QuoteDeclined::class);
            QueuedQuoteLinks::withdraw($context, $quote, self::MESSAGE_WITHDRAWN);
        }
    }
}

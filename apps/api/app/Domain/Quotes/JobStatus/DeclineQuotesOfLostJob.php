<?php

namespace App\Domain\Quotes\JobStatus;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\StatusFollowers\JobStatusFollower;
use App\Domain\Quotes\Events\QuoteDeclined;
use App\Domain\Quotes\Messages\QueuedLinks\QueuedQuoteLinks;
use App\Domain\Quotes\PersonErasure\QuotesErasureStep;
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
 * `quote.declined` je podnět myšlení (#1533) a složka u něj ukazuje aktéra (`quote_changes`, `by`), takže Bára pozná,
 * že nabídku neodmítl zákazník, ale řemeslník zakázku uzavřel.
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
        self::declineSent($context, $job->id);
    }

    /** Odmítne čekající nabídky zakázky `$jobId`; její řádek drží volající zamčený. Volá ji i výmaz člověka ({@see QuotesErasureStep}). */
    public static function declineSent(ActionContext $context, string $jobId): void
    {
        /** @var list<string> $pending */
        $pending = Quote::query()->where('job_id', $jobId)->where('state', Quote::SENT)->orderBy('id')->pluck('id')->all();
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

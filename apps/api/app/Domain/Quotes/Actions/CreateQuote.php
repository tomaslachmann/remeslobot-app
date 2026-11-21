<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Jobs\Job;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Events\QuoteCreated;
use App\Domain\Quotes\Internal\RevisionRecords;
use App\Domain\Quotes\Quote;

/** Koncept nic neposílá; zákazník nemůže měnit nabídky ani jejich ceny. */
final readonly class CreateQuote implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $jobId, public QuoteContent $content) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $job = AggregateLookup::find(Job::class, $this->jobId);
        $quote = Quote::query()->create(['job_id' => $job->id, 'state' => 'draft', 'version' => 1]);
        $revision = RevisionRecords::write($quote, $this->content);
        $context->record(QuoteCreated::class, $quote->id, [
            'job_id' => $quote->job_id, 'revision_id' => $revision->id, 'revision_no' => $revision->revision_no,
        ]);

        return ['quote_id' => $quote->id, 'revision_id' => $revision->id, 'revision_no' => 1, 'version' => 1];
    }
}

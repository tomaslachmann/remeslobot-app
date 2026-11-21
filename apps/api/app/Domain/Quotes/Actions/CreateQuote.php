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
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;

/** Koncept nic neposílá; zákazník nemůže měnit nabídky ani jejich ceny. */
final readonly class CreateQuote implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $jobId, public QuoteContent $content) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $job = AggregateLookup::find(Job::class, $this->jobId);
        $quote = Quote::query()->create(['job_id' => $job->id, 'state' => Quote::DRAFT, 'version' => 1]);

        return $quote->recorded($context, QuoteRevision::write($quote, $this->content), QuoteCreated::class);
    }
}

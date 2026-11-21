<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Quotes\Events\QuoteSent;
use App\Domain\Quotes\Internal\RevisionRecords;
use App\Domain\Quotes\Quote;

/**
 * Zafixuje odeslanou podobu a zapíše událost. Doručení a zákaznický portál řeší #274/#634;
 * tato doménová akce sama žádný kanál nevolá. Peníze směrem ven jsou na povolení oblasti.
 */
final readonly class SendQuote implements ConcernsCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion
{
    public function __construct(public string $quoteId, public int $expectedVersion) {}

    public function customerId(): string
    {
        return JobCustomer::of(AggregateLookup::find(Quote::class, $this->quoteId)->job_id);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $quote = Quote::forChange($this->quoteId, $this->expectedVersion);
        $revision = $quote->latestRevision();
        if ($revision->sent_at !== null) {
            throw new Rejection('quote_already_sent', 'Tahle verze už byla odeslána.');
        }
        $revision->sent_at = now();
        $revision->save();
        $quote->state = 'sent';

        return RevisionRecords::recorded($context, $quote, $revision, QuoteSent::class);
    }
}

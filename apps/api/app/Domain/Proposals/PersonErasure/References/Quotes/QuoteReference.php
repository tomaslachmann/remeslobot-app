<?php

namespace App\Domain\Proposals\PersonErasure\References\Quotes;

use App\Domain\Jobs\Job;
use App\Domain\Proposals\PersonErasure\References\CardReference;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;

/** Nabídky zakázek člověka a jejich revize: karty poslání, stažení a slevy nabídky nesou `quote_id`. */
final readonly class QuoteReference implements CardReference
{
    public function name(): string
    {
        return 'quote';
    }

    public function idsOfPersons(array $personIds): array
    {
        $quotes = Quote::query()->whereIn('job_id', Job::query()->whereIn('customer_person_id', $personIds)->select('id'))->orderBy('id')->pluck('id')->all();
        $revisions = QuoteRevision::query()->whereIn('quote_id', $quotes)->orderBy('id')->pluck('id')->all();

        /** @var list<string> */
        return [...$quotes, ...$revisions];
    }
}

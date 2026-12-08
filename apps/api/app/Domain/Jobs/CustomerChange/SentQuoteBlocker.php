<?php

namespace App\Domain\Jobs\CustomerChange;

use App\Domain\Quotes\Quote;
use Illuminate\Support\Facades\DB;

/** Nabídka, která už zákazníkovi odešla (v jakémkoli stavu po konceptu): patří jemu a měnit ji nejde. */
final class SentQuoteBlocker implements CustomerChangeBlocker
{
    public function code(): string
    {
        return 'quote_sent';
    }

    public function blocks(string $jobId): bool
    {
        return DB::table('quotes')->where('job_id', $jobId)->where('state', '<>', Quote::DRAFT)->exists();
    }
}

<?php

namespace App\Domain\Jobs\CustomerChange;

use App\Domain\Quotes\Quote;

/**
 * Nabídka, která už zákazníkovi odešla (stav jiný než koncept: odeslaná, schválená, odmítnutá, prošlá): patří jemu
 * a měnit ji nejde. Koncept, který ještě nikdy neodešel, neblokuje.
 */
final class SentQuoteBlocker implements CustomerChangeBlocker
{
    public function code(): string
    {
        return 'quote_sent';
    }

    public function blocks(string $jobId): bool
    {
        // Veřejné čtení `SentQuotes::ofJob` hledá odeslanou verzi; tady stačí stav nabídky ({@see Quote::DRAFT} = nikdy neodešla).
        return Quote::query()->where('job_id', $jobId)->where('state', '<>', Quote::DRAFT)->exists();
    }
}

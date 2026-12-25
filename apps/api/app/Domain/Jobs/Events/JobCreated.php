<?php

namespace App\Domain\Jobs\Events;

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobSources;
use App\Domain\Jobs\JobStatus;

/**
 * Vznikla zakázka. Název, místo realizace ani jméno zákazníka v payloadu nejsou (ADR 0040);
 * v logu je jen ID zákazníka, počáteční stav, důvod uzavření (jen u importu ztracené nebo
 * zrušené zakázky) a zdroj. Zdroje jsou {@see JobSources}, takže nový kanál nevyžaduje změnu
 * schématu události.
 */
final class JobCreated implements ChangesLinkedRecord, Cueing, LinksAggregates
{
    use BelongsToJob, CuesJob;

    public function __construct(private JobSources $sources) {}

    public function name(): string
    {
        return 'job.created';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return [
            'customer_person_id' => Field::id(),
            'status' => Field::oneOf(...JobStatus::cases()),
            'source_channel' => Field::oneOf(...$this->sources->names()),
            'close_reason' => Field::oneOf(...CloseReason::cases())->nullable(),
        ];
    }

    /** Čtení zákazníka nese počet a seznam jeho zakázek. */
    public function linkedRecords(): array
    {
        return ['customer_person_id'];
    }
}

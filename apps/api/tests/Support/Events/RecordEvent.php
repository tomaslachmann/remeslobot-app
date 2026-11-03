<?php

namespace Tests\Support\Events;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Events\EventType;

/**
 * Testovací akce: zapíše jednu událost daného typu s daným agregátem a payloadem.
 */
final readonly class RecordEvent implements Action, Free
{
    /**
     * @param  class-string<EventType>  $type
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $type,
        public string $aggregateId,
        public array $payload,
    ) {}

    public function handle(ActionContext $context): array
    {
        $context->record($this->type, $this->aggregateId, $this->payload);

        return [];
    }
}

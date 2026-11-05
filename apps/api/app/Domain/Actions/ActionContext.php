<?php

namespace App\Domain\Actions;

use App\Domain\Events\EventCause;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventType;

final readonly class ActionContext
{
    public function __construct(
        public Actor $actor,
        public string $invocationId,
        private EventLog $events,
        /**
         * Podpis zařízení, se kterým příkaz přišel. Není ve vstupu příkazu, porovnávaném při opakování.
         * U akce s `RequiresSignature` ho `Actions::run` před provedením ověřil, pokud ho nenahradilo
         * povolení oblasti (`GrantReplacesSignature`).
         */
        public ?string $signature = null,
    ) {}

    public function companyId(): string
    {
        return $this->actor->companyId ?? throw new \LogicException('Uživatelská akce nemá firemní kontext.');
    }

    /**
     * Zapíše doménovou událost v transakci akce (ADR 0038): commitne se jen se změnou stavu.
     *
     * @param  class-string<EventType>  $type
     * @param  array<string, mixed>  $payload  přesně pole ze schématu typu, bez osobních údajů (ADR 0040)
     */
    public function record(string $type, string $aggregateId, array $payload = []): void
    {
        $this->events->append(
            new EventCause($this->companyId(), $this->actor->kind->value, $this->actor->id, $this->invocationId),
            $type,
            $aggregateId,
            $payload,
        );
    }
}

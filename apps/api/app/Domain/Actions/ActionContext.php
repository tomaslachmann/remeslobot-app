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
         * Podpis zařízení, který `Actions::run` před provedením skutečně ověřil, jinak `null`: akce bez
         * `RequiresSignature` ani akce, které podpis nahradilo povolení oblasti (`GrantReplacesSignature`),
         * ho nedostanou. Není ve vstupu příkazu, porovnávaném při opakování.
         */
        public ?string $signature = null,
        /** Zařízení, jehož klíč ten podpis ověřil (#516); `null` právě tehdy, když je `null` podpis. */
        public ?SigningDevice $signedBy = null,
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
            new EventCause($this->companyId(), $this->actor->kind->value, $this->actor->id, $this->invocationId, direct: $this->actor->ceiling === null),
            $type,
            $aggregateId,
            $payload,
        );
    }
}

<?php

namespace App\Domain\Events;

use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Log doménových událostí firmy a zároveň transakční outbox (ADR 0035, 0038).
 *
 * Událost se zapíše v transakci volajícího, takže vznikne, jen když se commitne i změna
 * stavu. Zapisuje jen `Actions::run` (RLS pustí zápis jen s jeho příznakem); měnit ani mazat
 * události aplikace nesmí. Čas, den firmy a transakci zápisu doplní databáze.
 */
final class EventLog
{
    private const string TABLE = 'domain_events';

    public function __construct(private readonly EventTypes $types) {}

    /**
     * @param  class-string<EventType>  $type
     * @param  array<string, mixed>  $payload
     * @return string ID události
     */
    public function append(EventCause $cause, string $type, string $aggregateId, array $payload = []): string
    {
        $eventType = $this->types->get($type);
        $this->types->assertPayload($eventType, $payload);
        $id = (string) Str::uuid7();

        DB::table(self::TABLE)->insert([
            'id' => $id,
            'company_id' => $cause->companyId,
            'type' => $eventType->name(),
            'schema_version' => $eventType->version(),
            'aggregate_type' => $eventType->aggregate(),
            'aggregate_id' => $aggregateId,
            // Typovaná vazba pro časovou osu zakázky (ADR 0038): jen události agregátu `job`.
            'job_id' => $eventType->aggregate() === 'job' ? $aggregateId : null,
            'actor_kind' => $cause->actorKind,
            'actor_id' => $cause->actorId,
            'causation_id' => $cause->invocationId,
            'payload' => json_encode((object) $payload, JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }

    /**
     * Událost firmy z `CompanyContext::run()` podle pořadí v logu.
     */
    public function find(int $seq): StoredEvent
    {
        CompanyContext::active();
        $row = DB::table(self::TABLE)->where('seq', $seq)->first();

        return $row instanceof stdClass
            ? StoredEvent::fromRow($row, $this->types)
            : throw new LogicException("Událost {$seq} v logu firmy není.");
    }
}

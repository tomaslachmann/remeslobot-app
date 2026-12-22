<?php

namespace App\Domain\Events;

use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use stdClass;
use UnexpectedValueException;

/**
 * Událost, jak leží v logu `domain_events`.
 */
final readonly class StoredEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public int $seq,
        public string $type,
        public int $version,
        public string $aggregateType,
        public string $aggregateId,
        public string $actorKind,
        public ?string $actorId,
        public string $causationId,
        public CarbonImmutable $occurredAt,
        public LocalDate $localDate,
        public array $payload,
        private ?EventType $eventType = null,
        /** Aktér jednal bez stropu verdiktu ({@see EventCause::$direct}). */
        public bool $direct = false,
    ) {}

    /**
     * Je událost tohoto typu? Porovnává přes registr, jméno typu se v kódu neopisuje.
     *
     * @param  class-string<EventType>  $type
     */
    public function is(string $type): bool
    {
        return $this->eventType instanceof $type;
    }

    public static function fromRow(stdClass $row, EventTypes $types): self
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode(self::string($row, 'payload'), true, flags: JSON_THROW_ON_ERROR);

        return new self(
            id: self::string($row, 'id'),
            companyId: self::string($row, 'company_id'),
            seq: (int) self::string($row, 'seq'),
            type: self::string($row, 'type'),
            version: (int) self::string($row, 'schema_version'),
            aggregateType: self::string($row, 'aggregate_type'),
            aggregateId: self::string($row, 'aggregate_id'),
            actorKind: self::string($row, 'actor_kind'),
            actorId: is_string($row->actor_id ?? null) ? $row->actor_id : null,
            causationId: self::string($row, 'causation_id'),
            occurredAt: CarbonImmutable::parse(self::string($row, 'occurred_at')),
            localDate: LocalDate::fromString(self::string($row, 'local_date')),
            payload: $payload,
            eventType: $types->named(self::string($row, 'type')),
            direct: is_bool($row->direct ?? null) ? $row->direct : throw new UnexpectedValueException('Řádek události nemá příznak direct.'),
        );
    }

    private static function string(stdClass $row, string $column): string
    {
        $value = $row->{$column} ?? null;

        return is_scalar($value) ? (string) $value : '';
    }
}

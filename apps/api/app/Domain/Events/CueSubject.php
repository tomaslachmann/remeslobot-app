<?php

namespace App\Domain\Events;

/**
 * Nad kým se parťák zamyslí ({@see Cueing}): člověk přes jeho místnost, zakázka, nebo celá firma
 * (ADR 0044). Druh je jméno subjektu tahu a stejné hodnoty hlídá CHECK
 * `assistant_cues_subject_type_check`.
 */
final readonly class CueSubject
{
    public const string ROOM = 'room';

    public const string JOB = 'job';

    public const string COMPANY = 'company';

    /** Druhy subjektu podnětu. */
    public const array TYPES = [self::ROOM, self::JOB, self::COMPANY];

    private function __construct(
        public string $type,
        public string $id,
    ) {}

    public static function room(string $roomId): self
    {
        return new self(self::ROOM, $roomId);
    }

    public static function job(string $jobId): self
    {
        return new self(self::JOB, $jobId);
    }

    /** Celá firma: subjekt je firma sama, jeho ID je ID firmy. */
    public static function company(string $companyId): self
    {
        return new self(self::COMPANY, $companyId);
    }
}

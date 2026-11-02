<?php

namespace App\Domain\Proposals\Subjects;

/**
 * Subjekt návrhu, jak ho nese návrh (`subject_type`, `subject_id`): modul druhu nebo příkazu
 * podle něj ověří, že obsah patří tam, kam návrh.
 */
final readonly class SubjectRef
{
    public function __construct(
        public string $type,
        public string $id,
    ) {}
}

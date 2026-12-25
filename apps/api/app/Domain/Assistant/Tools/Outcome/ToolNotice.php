<?php

namespace App\Domain\Assistant\Tools\Outcome;

/**
 * Vlastní shrnutí nástroje pro „proveď a oznam“. U zprávy zákazníkovi čeká na úspěch
 * předání režimem. U domluveného termínu může nést zakázku pro kartu poptávky.
 */
final readonly class ToolNotice
{
    public function __construct(
        public string $text,
        public ?string $jobId = null,
        public bool $afterHandOver = false,
    ) {}
}

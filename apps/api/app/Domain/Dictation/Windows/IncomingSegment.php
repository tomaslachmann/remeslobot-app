<?php

namespace App\Domain\Dictation\Windows;

/**
 * Finální segment, jak ho v okně poslala gateway (#108): `segment_id` od providera přepisu, text
 * a čas v nahrávce.
 */
final readonly class IncomingSegment
{
    public function __construct(
        public string $segmentId,
        public string $text,
        public int $startMs,
        public int $endMs,
    ) {}
}

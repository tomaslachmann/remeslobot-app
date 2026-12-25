<?php

namespace App\Domain\Assistant\Subjects;

/** Popis subjektu, když spolu s textem předává i údaj o tom, co do něj vložil. */
final readonly class SubjectDescription
{
    public function __construct(public string $text, public bool $includesSearchHistory) {}
}

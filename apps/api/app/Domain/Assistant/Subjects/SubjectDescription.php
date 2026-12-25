<?php

namespace App\Domain\Assistant\Subjects;

/** Popis subjektu, když spolu s textem předává i to, které části do něj vložil. */
final readonly class SubjectDescription
{
    /** @param  list<string>  $parts  jména vložených částí; zná je jen subjekt a jeho čtenáři, jádro je přenáší */
    public function __construct(public string $text, public array $parts = []) {}
}

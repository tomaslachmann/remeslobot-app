<?php

namespace Tests\Support\Assistant\BlindFake;

/** Id, které fake poslal ve volání nástroje, a v promptu nebylo. */
final readonly class Violation
{
    public function __construct(public string $tool, public string $id) {}

    public function message(): string
    {
        return "fake poslal id, které v promptu není: `{$this->id}` ve volání `{$this->tool}`";
    }
}

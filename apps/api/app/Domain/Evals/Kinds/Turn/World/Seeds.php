<?php

namespace App\Domain\Evals\Kinds\Turn\World;

/**
 * ID agregátů, které seed běhu založil, po fixturách v pořadí z případu (`jobs` → první, druhá…
 * zakázka z `fixtures.jobs`). Trajektorie na ně odkazuje (`{fixture: jobs.0}`), protože ID vznikne
 * až v běhu a v případu ho napsat nejde (review #440, kolo 2, S1).
 */
final class Seeds
{
    /** @var array<string, list<string>> */
    private array $ids = [];

    public function add(string $fixture, string $id): void
    {
        $this->ids[$fixture][] = $id;
    }

    /** ID `$index`-tého agregátu fixtury `$fixture` (od nuly), nebo `null`, když ho seed nezaložil. */
    public function id(string $fixture, int $index): ?string
    {
        return $this->ids[$fixture][$index] ?? null;
    }
}

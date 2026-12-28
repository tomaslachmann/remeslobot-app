<?php

namespace App\Domain\Rules\Authorization;

/** Téma obsahu úkonu ({@see Act}): oblast, o které zpráva mluví. */
final readonly class Topic
{
    public function __construct(
        public string $name,
        /** Je z kódu (šablona, typ úkonu)? Téma, které u vlastního textu určil model, důvěryhodné není (ADR 0051, invariant 3). */
        public bool $trusted,
    ) {}
}

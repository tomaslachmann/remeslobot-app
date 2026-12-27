<?php

namespace App\Domain\Rules\Authorization;

/** Co o úkonu říká jeden druh dohod ({@see Judge}): provedení s dohodou, která rozhodla, a případně informování. */
final readonly class Judgement
{
    public function __construct(
        public Reason $reason,
        /** Jak se má řemeslník o úkonu dozvědět; `null`, když o tom druh nemluví. */
        public ?Inform $inform = null,
    ) {}
}

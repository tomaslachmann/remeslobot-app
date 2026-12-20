<?php

namespace App\Domain\Proposals\Types\Question;

/**
 * Obsah otázky {@see AnsweredBySentence}, jehož některé možnosti smí řemeslník dát jen ťuknutím na kartě, ne větou v rozhovoru
 * (#1635): ťuknutí něco udělá v telefonu (třeba požádá o oprávnění systému), a věta by to přeskočila. Co obsah vyjmenuje,
 * Bára za řemeslníka nezapíše a model tu možnost nedostane mezi odpověďmi větou.
 */
interface CardOnlyAnswers
{
    /**
     * @param  array<string, mixed>  $payload  ověřený obsah
     * @return list<string>
     */
    public function cardOnlyOptions(array $payload): array;
}

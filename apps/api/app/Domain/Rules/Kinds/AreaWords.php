<?php

namespace App\Domain\Rules\Kinds;

/** Slova jedné oblasti ({@see MessageAreas}) pro otázku, co platí, když si dvě dohody odporují ({@see AskedInQuestion}). */
final readonly class AreaWords
{
    /**
     * @param  string  $at  „u termínů“: všechno, co Bára v oblasti dělá
     * @param  string  $atMessages  „u zpráv o termínech“: jen zprávy zákazníkům
     * @param  string  $messages  „zprávy o termínech“: co z nich posílá
     * @param  Spoken  $acts  Bára v oblasti jedná sama
     * @param  Spoken  $silent  sama o ní nepíše
     * @param  Spoken  $writes  zákaz psát neplatí
     */
    public function __construct(public string $at, public string $atMessages, public string $messages, public Spoken $acts, public Spoken $silent, public Spoken $writes) {}

    /** Oblast, o které se píše slovy `$about` („o termínech“). */
    public static function about(string $about, string $at, Spoken $acts): self
    {
        return new self($at, "u zpráv {$about}", "zprávy {$about}", $acts, new Spoken("zákazníkům {$about} {sama} nepsal{a}", "zákazníkům {$about} {sama} nepíšu"), new Spoken("zákazníkům {$about} mohl{a} psát", "zákazníkům {$about} psát můžu"));
    }
}

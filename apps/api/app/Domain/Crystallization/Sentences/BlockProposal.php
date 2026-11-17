<?php

namespace App\Domain\Crystallization\Sentences;

/**
 * Jeden návrh z hotového bloku, jak ho modul druhu věty složil: odložený příkaz schválení (#31),
 * jeho vstup a klíč, který návrh v bloku rozliší (řádek, nebo celý blok). Klíč je stálý pro
 * tentýž blok, takže opakovaný konec diktátu návrh nezdvojí. Hotový blok nikdy nic neprovede
 * sám, vždy jde ke schválení (ADR 0042).
 */
final readonly class BlockProposal
{
    /**
     * @param  string  $key  rozlišení návrhu v bloku (`row_id` řádku, u návrhu z celého bloku stálé jméno)
     * @param  string  $command  jméno odloženého příkazu
     * @param  array<string, mixed>  $input  vstup příkazu
     */
    public function __construct(public string $key, public string $command, public array $input) {}
}

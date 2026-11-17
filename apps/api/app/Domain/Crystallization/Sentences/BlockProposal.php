<?php

namespace App\Domain\Crystallization\Sentences;

/**
 * Hotový blok převedený modulem druhu věty na odložený příkaz schválení (#31): jméno příkazu
 * z registru odložených příkazů a jeho vstup. Hotový blok nikdy nic neprovede sám, vždy jde
 * ke schválení (ADR 0042).
 */
final readonly class BlockProposal
{
    /**
     * @param  string  $command  jméno odloženého příkazu
     * @param  array<string, mixed>  $input  vstup příkazu
     */
    public function __construct(public string $command, public array $input) {}
}

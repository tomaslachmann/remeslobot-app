<?php

namespace App\Domain\Proposals\Types;

/**
 * Odložený příkaz v obsahu návrhu: jméno modulu (`DeferredCommands`) a jeho vstup. Obsah karty, na kterou se Bára ptá
 * i s dohodou o samostatnosti (srážka dvou zákazníků), to řekne v `$askedDespiteAgreement`: „příště se neptat“ (#488) by
 * na ní nic neušetřilo, proto volbu nemá, ať by příkaz jinak provedl cokoli.
 */
final readonly class CommandCall
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(
        public string $name,
        public array $input,
        public bool $askedDespiteAgreement = false,
    ) {}
}

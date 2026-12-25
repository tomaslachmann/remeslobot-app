<?php

namespace App\Domain\Proposals\Types;

/**
 * Odložený příkaz v obsahu návrhu: jméno modulu (`DeferredCommands`) a jeho vstup. Obsah karty, na kterou se Bára ptá
 * i s dohodou o samostatnosti (srážka dvou zákazníků, přesun termínů, o kterých řemeslník řekl něco sám), to řekne
 * v `$askedDespiteAgreement`: dohoda takovou kartu nevyřídí a „příště se neptat“ (#488) by na ní nic neušetřilo, proto
 * volbu nemá, ať by příkaz jinak provedl cokoli.
 */
final readonly class CommandCall
{
    /** Pole příkazu v uložené kartě schválení, které nese `$askedDespiteAgreement`; bez něj platí `false`. */
    public const string ASKED_DESPITE_AGREEMENT = 'asked_despite_agreement';

    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(
        public string $name,
        public array $input,
        public bool $askedDespiteAgreement = false,
    ) {}
}

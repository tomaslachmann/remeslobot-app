<?php

namespace App\Domain\Company\Persona;

use App\Domain\Company\Principal\Principal;

/**
 * Persona parťáka firmy (CONTEXT: Parťák): jméno a rod, jak se představí zákazníkovi, a jak
 * oslovuje řemeslníka. Šablony zpráv a oznámení AI a vrstva 4 kontextu tahu ji dostanou jako
 * parametr. Pro texty zákazníkovi nese i to, za koho parťák mluví ({@see self::speakingFor()}, #1061).
 */
final readonly class AssistantPersona
{
    public function __construct(
        public string $name,
        public AssistantGender $gender,
        public TradesmanAddress $tradesmanAddress,
        private ?Principal $principal = null,
    ) {}

    /** Táž persona, která oslovuje řemeslníka podle `$address` (oslovení člena, jehož rozhovor parťák vede, #1646). */
    public function addressing(TradesmanAddress $address): self
    {
        return new self($this->name, $this->gender, $address, $this->principal);
    }

    /** Táž persona, která mluví za `$principal` (texty pro zákazníka, {@see Principal::of()}). */
    public function speakingFor(?Principal $principal): self
    {
        return new self($this->name, $this->gender, $this->tradesmanAddress, $principal);
    }

    /** Za koho persona mluví; neznámý zastupovaný je zástupný „řemeslník“ ({@see Principal::placeholder()}). */
    public function principal(): Principal
    {
        return $this->principal ?? Principal::placeholder();
    }
}
